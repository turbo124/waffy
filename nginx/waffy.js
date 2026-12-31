import crypto from 'crypto';
import table from './table.js';

const PAGE = 512;
const BATCH = 4096;

function network(hex, bits) {
    const n = bits >> 2;
    const remainder = bits % 4;
    let key = hex.slice(0, n);
    if (remainder) {
        key += (parseInt(hex[n], 16) & (15 << (4 - remainder))).toString(16);
    }
    return key.padEnd(hex.length, '0') + '/' + bits;
}

function validKey(key) {
    if (typeof key !== 'string' || !/^(?:[0-9a-f]{8}|[0-9a-f]{32})\/(?:0|[1-9]\d{0,2})$/.test(key)) {
        return false;
    }
    const [hex, bits] = key.split('/');
    return Number(bits) <= hex.length * 4 && network(hex, Number(bits)) === key;
}

function active() {
    return ngx.shared.waffy_meta.get('active') ||
        '{"slot":0,"revision":0,"v4":{},"v6":{},"count":0,"published":0}';
}

function zone(slot) {
    return slot ? ngx.shared.waffy_b : ngx.shared.waffy_a;
}

function consistent(data, state) {
    return Number(data.get('revision') || 0) === state.revision;
}

// During a small edit, readers see the old values of just the affected keys.
// A change of marker invalidates the whole lookup, including the prefix index.
function blocked(r) {
    const hex = r.rawVariables.binary_remote_addr.toString('hex');
    if (hex.length !== 8 && hex.length !== 32) return 'error';
    const now = Date.now();
    for (let attempt = 0; attempt < 3; attempt++) {
        const marker = active();
        const state = JSON.parse(marker);
        const data = zone(state.slot);
        if (!state.editing && !consistent(data, state)) {
            if (marker !== active()) continue;
            return 'error';
        }
        const prefixes = hex.length === 8 ? state.v4 : state.v6;
        let result = '0';
        for (const mask in prefixes) {
            const bits = Number(mask);
            const key = bits === hex.length * 4 ? hex + '/' + mask : network(hex, bits);
            let expiry = state.editing ? ngx.shared.waffy_patch.get(key) : undefined;
            if (expiry === undefined) expiry = table.expiry(data.get(key));
            if (expiry === 0 || expiry > now) {
                result = '1';
                break;
            }
        }
        if (marker === active()) return result;
    }
    return 'error';
}

function fail(status, message) {
    const error = new Error(message);
    error.status = status;
    throw error;
}

function publish(state, data) {
    state.revision++;
    state.published = Date.now();
    data.set('size', String(state.count));
    data.set('revision', String(state.revision));
    ngx.shared.waffy_meta.set('active', JSON.stringify(state));
    return {ok: true, revision: state.revision, count: state.count};
}

// The overlay is bounded by the submitted batch, independent of list size.
// Moving a heap entry changes only its index, not the request-time decision.
function edit(state, data, keys, deadline, limit) {
    const marker = active();
    const meta = ngx.shared.waffy_meta;
    const patch = ngx.shared.waffy_patch;
    let count = state.count;
    patch.clear();
    for (const key of new Set(keys)) {
        const old = table.expiry(data.get(key));
        if (old === deadline) continue;
        if (old < 0) count++;
        if (deadline < 0) count--;
        patch.set(key, old);
    }
    if (count > limit) fail(507, 'Snapshot exceeds entry limit');
    const journal = new Map();
    const entries = new table.Table(data, state, journal);
    const previousSize = state.count;
    const previousRevision = state.revision;
    meta.set('active', JSON.stringify({...state, editing: true}));
    try {
        for (const key of keys) entries.change(key, deadline);
        return publish(state, data);
    } catch (error) {
        for (const [key, value] of journal) {
            if (value === undefined) data.delete(key);
        }
        for (const [key, value] of journal) {
            if (value !== undefined) data.set(key, value);
        }
        data.set('size', String(previousSize));
        data.set('revision', String(previousRevision));
        meta.set('active', marker);
        throw error;
    }
}

// Expired keys already fail the time check on every worker. Reclaim a bounded
// number at a time without blocking lookups of any still-live addresses.
function reclaim(state, data) {
    const entries = new table.Table(data, state);
    const now = Date.now();
    if (!entries.due(now)) return false;
    for (let i = 0; i < 128 && entries.due(now); ++i) {
        entries.change(data.get('@1'), -1);
    }
    // Expiration is not an external write. Retain the policy revision but
    // invalidate paged cursors whenever the order changes.
    state.sweep = (state.sweep || 0) + 1;
    data.set('size', String(state.count));
    ngx.shared.waffy_meta.set('active', JSON.stringify(state));
    return entries.due(now);
}

function validateBatch(input, max) {
    if (!input || !Array.isArray(input.keys) || input.keys.length > max ||
        !input.keys.every(validKey)) fail(400, 'Invalid network keys');
}

function validateTTL(ttl) {
    if (!Number.isInteger(ttl) || ttl < 0 || ttl > 31536000) fail(400, 'Invalid TTL');
}

// Full replacement writes only the inactive slot. Each call removes or stages
// at most PAGE entries. A concurrent ordinary edit supersedes the upload.
function snapshot(state, input, limit) {
    const meta = ngx.shared.waffy_meta;
    const slot = 1 - state.slot;
    const data = zone(slot);
    if (typeof input.id !== 'string' || !/^[a-f0-9]{32}$/.test(input.id)) fail(400, 'Invalid upload ID');
    let stage;
    if (input.action === 'begin') {
        validateTTL(input.ttl);
        if (!Number.isInteger(input.count) || input.count < 0 || !/^[a-f0-9]{64}$/.test(input.digest)) {
            fail(400, 'Invalid manifest');
        }
        if (input.count > limit) fail(507, 'Snapshot exceeds entry limit');
        stage = {id: input.id, base: state.revision, expected: input.count, digest: input.digest,
            hash: '', deadline: input.ttl ? Date.now() + input.ttl * 1000 : 0,
            next: {slot, revision: state.revision, count: 0, v4: {}, v6: {}}};
    } else {
        stage = JSON.parse(meta.get('upload') || 'null');
        if (!stage || stage.id !== input.id || stage.base !== state.revision) fail(409, 'Stale upload');
    }

    if (input.action === 'begin' || input.action === 'prepare') {
        if (stage.next.count) fail(409, 'Already uploading');
        let remaining = Number(data.get('size') || 0);
        for (let n = 0; remaining && n < PAGE; ++n) {
            const key = data.get('@' + remaining);
            data.delete(key);
            data.delete('@' + remaining--);
        }
        data.set('size', String(remaining));
        meta.set('upload', JSON.stringify(stage));
        return {ok: true, remaining};
    }
    const next = stage.next;
    if (Number(data.get('size') || 0) !== next.count) fail(409, 'Incomplete staging slot');
    if (input.action === 'commit') {
        if (next.count !== stage.expected || (stage.hash || crypto.createHash('sha256').digest('hex')) !== stage.digest) fail(409, 'Incomplete snapshot');
        if (stage.deadline && stage.deadline <= Date.now()) fail(409, 'Expired snapshot');
        return publish(next, data);
    }
    if (input.action !== 'append') fail(400, 'Invalid upload action');
    validateBatch(input, PAGE);
    if (input.offset !== next.count || next.count + input.keys.length > stage.expected) {
        fail(409, 'Unexpected chunk');
    }
    const entries = new table.Table(data, next);
    for (const key of input.keys) {
        if (data.has(key)) fail(409, 'Duplicate snapshot key');
        entries.change(key, stage.deadline);
        data.set('size', String(next.count));
    }
    stage.hash = crypto.createHash('sha256').update(stage.hash + input.keys.join('\n')).digest('hex');
    meta.set('upload', JSON.stringify(stage));
    return {ok: true, count: next.count};
}

function operation(r, input) {
    const state = JSON.parse(active());
    const data = zone(state.slot);
    const limit = Number(r.variables.waffy_limit);
    if (!Number.isInteger(limit) || limit < 1) fail(500, 'Missing capacity configuration');
    if (r.uri === '/v1/snapshot' && r.method === 'PUT' && input) {
        return snapshot(state, input, limit);
    }
    if (state.editing || !consistent(data, state)) fail(503, 'Inconsistent active revision');
    const cursor = state.revision + '-' + (state.sweep || 0);
    if (r.uri === '/v1/entries' && r.method === 'GET') {
        const offset = Number(r.args.offset || 0);
        if (!Number.isInteger(offset) || offset < 0 || offset > state.count) fail(400, 'Invalid offset');
        if (offset && r.args.cursor !== cursor) fail(409, 'List changed during export');
        const now = Date.now();
        const keys = [];
        let i = offset;
        while (i < state.count && i < offset + PAGE) {
            const key = data.get('@' + ++i);
            const expiry = table.expiry(data.get(key));
            if (expiry === 0 || expiry > now) keys.push(key);
        }
        return {revision: state.revision, keys, cursor, next: i < state.count ? i : null};
    }
    if (reclaim(state, data)) return {sweeping: true};
    if (r.uri === '/v1/status' && r.method === 'GET') {
        return {revision: state.revision, count: state.count, limit, published: state.published,
            capacity: data.capacity, freePagesBytes: data.freeSpace()};
    }
    if (r.uri !== '/v1/entries' || !['PUT', 'DELETE'].includes(r.method)) fail(405, 'Unsupported method');
    validateBatch(input, BATCH);
    if (!input.keys.length) fail(400, 'Missing keys');
    validateTTL(input.ttl);
    const deadline = input.ttl ? Date.now() + input.ttl * 1000 : 0;
    return edit(state, data, input.keys, r.method === 'DELETE' ? -1 : deadline, limit);
}

function manage(r) {
    r.headersOut['Content-Type'] = 'application/json';
    if (r.remoteAddress !== 'unix:') return r.return(403, '{"error":"Unix socket required"}');
    if (r.uri === '/v1/health' && r.method === 'GET') {
        return r.return(200, JSON.stringify({ok: true, njs: njs.version}));
    }
    let input;
    if (r.method !== 'GET') {
        try {
            input = JSON.parse(r.requestText);
        } catch (error) {
            return r.return(400, '{"error":"Expected JSON"}');
        }
    }
    const lock = ngx.shared.waffy_lock;
    if (!lock.add('writer', '1')) return r.return(409, '{"error":"Busy"}');
    let result, status = 200;
    try {
        result = operation(r, input);
    } catch (error) {
        status = error.status || 500;
        if (status === 500) r.error('Waffy: ' + error);
        result = {error: error.status ? error.message : 'Dictionary operation failed'};
    } finally {
        lock.delete('writer');
    }
    r.return(status, JSON.stringify(result));
}

export default {blocked, manage};
