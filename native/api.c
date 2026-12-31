#include "waffy.h"
#include <json-c/json.h>
#include <openssl/sha.h>

#define BODY_MAX (256 * 1024)
#define KEY_MAX 36
#define TIMED_KEY_MAX (KEY_MAX + 1 + 15)
#define REPLY_MAX (1024 + WAFFY_PAGE * (KEY_MAX + 3))

typedef enum {
    STATUS, LIST, ADD, REMOVE, BEGIN_UPLOAD, APPEND, COMMIT
} operation_t;

typedef struct {
    operation_t operation;
    waffy_key_t *keys;
    uint32_t count, ttl, offset;
    ngx_str_t cursor, chunk;
    u_char id[32], digest[64];
    u_char policy[32], token[32], parent[32];
    uint64_t revision, deadline, *deadlines;
    ngx_flag_t health;
} command_t;

static ngx_int_t
send_json(ngx_http_request_t *r, ngx_uint_t status, u_char *body, size_t len)
{
    ngx_str_t content_type = ngx_string("application/json");
    ngx_http_complex_value_t value;
    ngx_memzero(&value, sizeof(value));
    value.value.data = body;
    value.value.len = len;
    return ngx_http_send_response(r, status, &content_type, &value);
}

#define respond(r, code, text) send_json(r, code, (u_char *) text, sizeof(text) - 1)

static ngx_int_t
failure(ngx_http_request_t *r, ngx_int_t status)
{
    switch (status) {
    case 400: return respond(r, 400, "{\"error\":\"Invalid request\"}");
    case 409: return respond(r, 409, "{\"error\":\"Policy, revision, cursor or upload conflict\"}");
    case 413: return respond(r, 413, "{\"error\":\"Expected at most 256 KiB in memory\"}");
    case 503: return respond(r, 503, "{\"error\":\"Policy recovery required\"}");
    case 507: return respond(r, 507, "{\"error\":\"Entry limit exceeded\"}");
    default:  return respond(r, 500, "{\"error\":\"Internal error\"}");
    }
}

static int
hex_string(const u_char *p, size_t len)
{
    size_t i;
    for (i = 0; i < len; i++) {
        if (!(p[i] >= '0' && p[i] <= '9') && !(p[i] >= 'a' && p[i] <= 'f')) {
            return 0;
        }
    }
    return 1;
}

static const char *
string_value(json_object *v)
{
    const char *p;
    if (!json_object_is_type(v, json_type_string)) {
        return NULL;
    }
    p = json_object_get_string(v);
    return p && ngx_strlen(p) == (size_t) json_object_get_string_len(v) ? p : NULL;
}

static int
hex_field(json_object *body, const char *name, u_char *dest, size_t size)
{
    const char *p = string_value(json_object_object_get(body, name));
    if (!p || ngx_strlen(p) != size || !hex_string((const u_char *) p, size)) {
        return 0;
    }
    ngx_memcpy(dest, p, size);
    return 1;
}

static int
number_field(json_object *body, const char *name, uint32_t *dest, uint32_t max)
{
    json_object *v = json_object_object_get(body, name);
    int64_t n;
    if (!json_object_is_type(v, json_type_int)) {
        return 0;
    }
    n = json_object_get_int64(v);
    if (n < 0 || n > max) {
        return 0;
    }
    *dest = (uint32_t) n;
    return 1;
}

static int
nonnegative_field(json_object *body, const char *name, uint64_t *dest)
{
    json_object *v = json_object_object_get(body, name);
    if (!json_object_is_type(v, json_type_int) || json_object_get_int64(v) < 0
        || json_object_get_uint64(v) > INT64_MAX) {
        return 0;
    }
    *dest = json_object_get_uint64(v);
    return 1;
}

static int
parse_key(u_char *p, size_t len, waffy_key_t *key)
{
    size_t i, n = len > 12 ? 32 : 8;
    ngx_int_t bits;
    waffy_key_t canonical;

    if (len < n + 2 || len > n + 4 || p[n] != '/' || !hex_string(p, n)
        || (p[n + 1] == '0' && len != n + 2)) {
        return 0;
    }
    bits = ngx_atoi(p + n + 1, len - n - 1);
    if (bits < 0 || bits > (ngx_int_t) n * 4) {
        return 0;
    }
    key->v6 = n == 32;
    key->bits = (u_char) bits;
    for (i = 0; i < n; i += 2) {
        key->addr[i / 2] = (u_char) ngx_hextoi(p + i, 2);
    }
    canonical = *key;
    waffy_mask(&canonical);
    return !ngx_memcmp(&canonical, key, sizeof(*key));
}

static int
compare_keys(const void *a, const void *b)
{
    return ngx_memcmp(a, b, sizeof(waffy_key_t));
}

static ngx_int_t
parse_batch(ngx_http_request_t *r, json_object *body, command_t *cmd)
{
    json_object *array = json_object_object_get(body, "keys");
    size_t n, i, len, key_len;
    off_t deadline;
    int append = cmd->operation == APPEND;
    u_char *p, *separator, *end = NULL;

    if (!json_object_is_type(array, json_type_array)) {
        return 400;
    }
    n = json_object_array_length(array);
    if (!n || n > (append ? WAFFY_PAGE : WAFFY_BATCH)) {
        return 400;
    }
    cmd->keys = ngx_pcalloc(r->pool, n * sizeof(waffy_key_t));
    if (!cmd->keys) {
        return 500;
    }
    if (append) {
        /* Reserve space for the previous ASCII digest before the chunk. */
        cmd->chunk.data = ngx_pnalloc(r->pool, 64 + n * (TIMED_KEY_MAX + 1));
        if (!cmd->chunk.data) {
            return 500;
        }
        end = cmd->chunk.data + 64;
        if (cmd->revision) {
            cmd->deadlines = ngx_palloc(r->pool, n * sizeof(uint64_t));
            if (!cmd->deadlines) {
                return 500;
            }
        }
    }
    for (i = 0; i < n; i++) {
        p = (u_char *) string_value(json_object_array_get_idx(array, i));
        if (!p || (len = ngx_strlen(p)) > TIMED_KEY_MAX) {
            return 400;
        }
        key_len = len;
        if (cmd->deadlines) {
            separator = ngx_strlchr(p, p + len, '@');
            if (!separator || p + len - separator > 16) {
                return 400;
            }
            key_len = separator - p;
            deadline = ngx_atoof(separator + 1, len - key_len - 1);
            if (deadline < 0) {
                return 400;
            }
            cmd->deadlines[i] = (uint64_t) deadline;
        }
        if (!parse_key(p, key_len, &cmd->keys[i])) {
            return 400;
        }
        if (append) {
            if (i) {
                *end++ = '\n';
            }
            end = ngx_cpymem(end, p, len);
        }
    }
    if (append) {
        cmd->chunk.len = end - cmd->chunk.data;
        /* Preserve key/deadline pairs. The inactive table checks duplicates. */
        if (cmd->deadlines) {
            cmd->count = (uint32_t) n;
            return NGX_OK;
        }
    }
    /* Hash in original wire order, validate unique keys in sorted order. */
    ngx_qsort(cmd->keys, n, sizeof(waffy_key_t), compare_keys);
    for (i = 0; i < n; i++) {
        if (cmd->count && !compare_keys(&cmd->keys[cmd->count - 1], &cmd->keys[i])) {
            if (append) {
                return 409;
            }
            continue;
        }
        cmd->keys[cmd->count++] = cmd->keys[i];
    }
    return NGX_OK;
}

static ngx_int_t
parse_command(ngx_http_request_t *r, json_object *body, command_t *cmd)
{
    const char *action;
    if (!json_object_is_type(body, json_type_object)) {
        return 400;
    }
    if (json_object_object_get_ex(body, "policy", NULL)) {
        if (!hex_field(body, "policy", cmd->policy, sizeof(cmd->policy))
            || !hex_field(body, "token", cmd->token, sizeof(cmd->token))
            || !nonnegative_field(body, "revision", &cmd->revision) || !cmd->revision) {
            return 400;
        }
        if (cmd->operation != BEGIN_UPLOAD &&
            (!hex_field(body, "parent", cmd->parent, sizeof(cmd->parent))
             || !nonnegative_field(body, "expiresAt", &cmd->deadline))) {
            return 400;
        }
    }
    if (cmd->operation == BEGIN_UPLOAD) {
        action = string_value(json_object_object_get(body, "action"));
        if (!action || !hex_field(body, "id", cmd->id, sizeof(cmd->id))) {
            return 400;
        }
        if (!ngx_strcmp(action, "commit")) {
            cmd->operation = COMMIT;
            return NGX_OK;
        }
        if (!ngx_strcmp(action, "append")) {
            cmd->operation = APPEND;
            if (!number_field(body, "offset", &cmd->offset, WAFFY_MAX)) {
                return 400;
            }
            return parse_batch(r, body, cmd);
        }
        if (ngx_strcmp(action, "begin")
            || !number_field(body, "count", &cmd->count, UINT32_MAX)
            || !hex_field(body, "digest", cmd->digest, sizeof(cmd->digest))) {
            return 400;
        }
    }
    if (!number_field(body, "ttl", &cmd->ttl, 31536000) || (cmd->revision && cmd->ttl)) {
        return 400;
    }
    return cmd->operation == BEGIN_UPLOAD ? NGX_OK : parse_batch(r, body, cmd);
}

static ngx_int_t
read_body(ngx_http_request_t *r, command_t *cmd)
{
    ngx_chain_t *cl;
    size_t size = 0;
    u_char *buf, *p;
    json_tokener *tok;
    json_object *body;
    ngx_int_t rc = 400;

    if (!r->request_body || !r->request_body->bufs) {
        return 400;
    }
    for (cl = r->request_body->bufs; cl; cl = cl->next) {
        if (cl->buf->in_file || ngx_buf_size(cl->buf) > (off_t) (BODY_MAX - size)) {
            return 413;
        }
        size += ngx_buf_size(cl->buf);
    }
    if (!size) {
        return 400;
    }
    p = buf = ngx_pnalloc(r->pool, size);
    if (!buf) {
        return 500;
    }
    for (cl = r->request_body->bufs; cl; cl = cl->next) {
        if (ngx_buf_size(cl->buf)) {
            p = ngx_cpymem(p, cl->buf->pos, ngx_buf_size(cl->buf));
        }
    }
    tok = json_tokener_new_ex(8);
    if (!tok) {
        return 500;
    }
    json_tokener_set_flags(tok, JSON_TOKENER_STRICT | JSON_TOKENER_VALIDATE_UTF8);
    body = json_tokener_parse_ex(tok, (char *) buf, (int) size);
    if (body && json_tokener_get_error(tok) == json_tokener_success
        && json_tokener_get_parse_end(tok) == size) {
        rc = parse_command(r, body, cmd);
    }
    json_object_put(body);
    json_tokener_free(tok);
    return rc;
}

static ngx_int_t
snapshot(waffy_state_t *s, command_t *cmd, uint64_t now)
{
    waffy_upload_t *upload = &s->upload;
    waffy_table_t *next = &s->tables[1 - s->active];
    u_char hash[SHA256_DIGEST_LENGTH];
    uint32_t i;
    size_t skip;
    ngx_int_t rc;

    if (cmd->operation == BEGIN_UPLOAD) {
        if (cmd->count > s->limit) {
            return 507;
        }
        waffy_reset(next);
        ngx_memcpy(upload->id, cmd->id, sizeof(cmd->id));
        ngx_memcpy(upload->digest, cmd->digest, sizeof(cmd->digest));
        upload->revision = cmd->revision;
        ngx_memcpy(upload->token, cmd->token, sizeof(cmd->token));
        upload->expected = cmd->count;
        upload->deadline = cmd->ttl ? now + (uint64_t) cmd->ttl * 1000 : 0;
        if (!SHA256((const u_char *) "", 0, hash)) {
            upload->id[0] = 0;
            return 500;
        }
        ngx_hex_dump(upload->hash, hash, sizeof(hash));
        return NGX_OK;
    }
    if (ngx_memcmp(upload->id, cmd->id, sizeof(cmd->id))
        || upload->revision != cmd->revision
        || ngx_memcmp(upload->token, cmd->token, sizeof(cmd->token))
        || (upload->deadline && upload->deadline <= now)) {
        return 409;
    }
    if (cmd->operation == COMMIT) {
        if (next->count != upload->expected
            || ngx_memcmp(upload->hash, upload->digest, sizeof(upload->hash))) {
            return 409;
        }
        s->active = 1 - s->active;
        return NGX_OK;
    }
    if (cmd->offset != next->count || next->count + cmd->count > upload->expected) {
        return 409;
    }
    skip = next->count ? 0 : 64;
    ngx_memcpy(cmd->chunk.data, upload->hash, 64);
    if (!SHA256(cmd->chunk.data + skip, cmd->chunk.len - skip, hash)) {
        return 500;
    }
    if (cmd->deadlines) {
        for (i = 0; i < cmd->count; i++) {
            rc = waffy_edit(next, s->limit, &cmd->keys[i], 1, cmd->deadlines[i], 0, 1);
            if (rc != NGX_OK) {
                upload->id[0] = 0;
                return rc;
            }
        }
        rc = NGX_OK;
    } else {
        rc = waffy_edit(next, s->limit, cmd->keys, cmd->count, upload->deadline, 0, 1);
    }
    if (rc == NGX_OK) {
        ngx_hex_dump(upload->hash, hash, sizeof(hash));
    }
    return rc;
}

static ngx_int_t
list_page(waffy_state_t *s, command_t *cmd, ngx_str_t *out)
{
    waffy_table_t *t = &s->tables[s->active];
    u_char cursor[48], *p;
    size_t len;
    uint32_t i;
    waffy_key_t *key;

    len = ngx_sprintf(cursor, "%uL-%uL", s->revision, s->sweep) - cursor;
    if (cmd->offset && (cmd->cursor.len != len || ngx_memcmp(cmd->cursor.data, cursor, len))) {
        return 409;
    }
    if (cmd->offset > t->count) {
        return 400;
    }
    p = ngx_sprintf(out->data, "{\"revision\":%uL,\"cursor\":\"%*s\",\"keys\":[",
                    s->revision, len, cursor);
    for (i = cmd->offset; i < t->count && i < cmd->offset + WAFFY_PAGE; i++) {
        if (i != cmd->offset) {
            *p++ = ',';
        }
        *p++ = '"';
        key = &t->entries[i + 1].key;
        p = ngx_hex_dump(p, key->addr, key->v6 ? 16 : 4);
        p = ngx_sprintf(p, "/%ui\"", (ngx_uint_t) key->bits);
    }
    p = i < t->count ? ngx_sprintf(p, "],\"next\":%uD}", i)
                     : ngx_sprintf(p, "],\"next\":null}");
    out->len = p - out->data;
    return NGX_OK;
}

static ngx_int_t
execute(waffy_conf_t *conf, command_t *cmd, ngx_str_t *out)
{
    waffy_state_t *s = conf->state;
    waffy_table_t *t = &s->tables[s->active];
    uint64_t now = waffy_now(), deadline;
    ngx_int_t rc;
    ngx_flag_t ready = !s->damaged && (!conf->policy.len || s->revision);

    if (!ready && (cmd->health || cmd->operation == LIST)) {
        return 503;
    }
    if (cmd->operation != STATUS && cmd->operation != LIST) {
        if (conf->policy.len) {
            if (!cmd->revision || ngx_memcmp(cmd->policy, conf->policy.data, 32)
                || cmd->revision < s->revision || (ready && cmd->revision == s->revision)) {
                return 409;
            }
            /* Deltas only apply to their exact predecessor. A cold or
             * interrupted zone requires a verified full publication. */
            if (cmd->operation < BEGIN_UPLOAD && (!ready || cmd->revision != s->revision + 1
                || ngx_memcmp(s->token, cmd->parent, 32))) {
                return 409;
            }
        } else if (cmd->revision) {
            return 409;
        }
    }

    if (cmd->operation >= BEGIN_UPLOAD) {
        rc = snapshot(s, cmd, now);
        if (rc != NGX_OK) {
            return rc;
        }
        if (cmd->operation != COMMIT) {
            out->len = ngx_sprintf(out->data, "{\"ok\":true,\"remaining\":0,\"count\":%uD}",
                                   s->tables[1 - s->active].count) - out->data;
            return NGX_OK;
        }
        t = &s->tables[s->active];
    } else {
        if (waffy_sweep(s, now) == NGX_AGAIN) {
            out->len = ngx_sprintf(out->data, "{\"sweeping\":true}") - out->data;
            return NGX_OK;
        }
        if (cmd->operation == LIST) {
            return list_page(s, cmd, out);
        }
        if (cmd->operation == STATUS) {
            out->len = ngx_sprintf(out->data,
                "{\"ok\":true,\"driver\":\"native\",\"revision\":%uL,\"published\":%uL,"
                "\"ready\":%s,\"policy\":\"%V\",\"token\":\"%s\",\"staged\":%uD,"
                "\"count\":%uD,\"limit\":%uD,\"expiring\":%uD,\"available\":%uD,"
                "\"capacity\":%uz,\"freePagesBytes\":%uz,\"entryBytes\":%uz,"
                "\"bucketsPerTable\":%uD,\"allowed\":%uL,\"blocked\":%uL}",
                s->revision, s->published, ready ? "true" : "false", &conf->policy, s->token,
                s->upload.id[0] ? s->tables[1 - s->active].count : (uint32_t) 0,
                t->count, s->limit, t->expiring,
                s->limit - t->count, conf->zone->shm.size,
                (size_t) conf->pool->pfree * ngx_pagesize, sizeof(waffy_entry_t),
                t->buckets, s->allowed, s->blocked) - out->data;
            return NGX_OK;
        }
        deadline = cmd->ttl ? now + (uint64_t) cmd->ttl * 1000 : cmd->deadline;
        rc = waffy_edit(t, s->limit, cmd->keys, cmd->count, deadline,
                        cmd->operation == REMOVE || (deadline && deadline <= now), 0);
        if (rc != NGX_OK) {
            return rc;
        }
    }
    /* Every external write invalidates the previous upload, including one
     * that began before an incremental change on another worker. */
    s->upload.id[0] = 0;
    s->published = now;
    if (cmd->revision) {
        s->revision = cmd->revision;
        ngx_memcpy(s->token, cmd->token, 32);
        s->damaged = 0;
    } else {
        s->revision++;
    }
    out->len = ngx_sprintf(out->data, "{\"ok\":true,\"revision\":%uL,\"count\":%uD}",
                           s->revision, t->count) - out->data;
    return NGX_OK;
}

static ngx_int_t
dispatch(ngx_http_request_t *r, command_t *cmd)
{
    ngx_str_t out;
    ngx_int_t rc;
    waffy_conf_t *conf = ngx_http_get_module_main_conf(r, ngx_http_waffy_module);

    out.data = ngx_pnalloc(r->pool, cmd->operation == LIST ? REPLY_MAX : 1024);
    if (!out.data) {
        return NGX_HTTP_INTERNAL_SERVER_ERROR;
    }
    ngx_shmtx_lock(&conf->pool->mutex);
    if (conf->state->editing && conf->policy.len && cmd->operation == STATUS) {
        /* The master released a dead worker's mutex. No table may be
         * traversed until rebuilt. Keep the revision as a lower bound. */
        conf->state->damaged = 1;
        conf->state->upload.id[0] = 0;
        waffy_reset(&conf->state->tables[0]);
        waffy_reset(&conf->state->tables[1]);
        ngx_memory_barrier();
        conf->state->editing = 0;
    }
    if (conf->state->editing) {
        rc = 503;
    } else {
        conf->state->editing = 1;
        ngx_memory_barrier();
        rc = execute(conf, cmd, &out);
        ngx_memory_barrier();
        conf->state->editing = 0;
    }
    ngx_shmtx_unlock(&conf->pool->mutex);
    return rc == NGX_OK ? send_json(r, 200, out.data, out.len) : failure(r, rc);
}

#define route(path) (r->uri.len == sizeof(path) - 1 && !ngx_memcmp(r->uri.data, path, sizeof(path) - 1))

static void
body_ready(ngx_http_request_t *r)
{
    command_t cmd;
    ngx_int_t rc;
    ngx_memzero(&cmd, sizeof(cmd));
    cmd.operation = route("/v1/snapshot") ? BEGIN_UPLOAD : (r->method == NGX_HTTP_PUT ? ADD : REMOVE);
    rc = read_body(r, &cmd);
    ngx_http_finalize_request(r, rc == NGX_OK ? dispatch(r, &cmd) : failure(r, rc));
}

ngx_int_t
waffy_api(ngx_http_request_t *r)
{
    command_t cmd;
    ngx_int_t rc, offset;
    ngx_str_t arg;

    /* Check the listener, independent of real-IP processing and request headers. */
    if (r != r->main || r->connection->listening->sockaddr->sa_family != AF_UNIX) {
        return respond(r, 403, "{\"error\":\"Unix socket required\"}");
    }
    if (r->method == NGX_HTTP_GET) {
        ngx_memzero(&cmd, sizeof(cmd));
        if (route("/v1/entries")) {
            cmd.operation = LIST;
            if (ngx_http_arg(r, (u_char *) "offset", 6, &arg) == NGX_OK) {
                offset = ngx_atoi(arg.data, arg.len);
                if (offset < 0 || offset > WAFFY_MAX) {
                    return failure(r, 400);
                }
                cmd.offset = (uint32_t) offset;
                ngx_http_arg(r, (u_char *) "cursor", 6, &cmd.cursor);
            }
        } else if (route("/v1/status") || route("/v1/metrics") || route("/v1/health")) {
            cmd.operation = STATUS;
            cmd.health = route("/v1/health");
        } else {
            return respond(r, 404, "{\"error\":\"Unknown endpoint\"}");
        }
        return dispatch(r, &cmd);
    }
    if ((route("/v1/entries") && (r->method == NGX_HTTP_PUT || r->method == NGX_HTTP_DELETE))
        || (route("/v1/snapshot") && r->method == NGX_HTTP_PUT)) {
        rc = ngx_http_read_client_request_body(r, body_ready);
        return rc >= NGX_HTTP_SPECIAL_RESPONSE ? rc : NGX_DONE;
    }
    return respond(r, 405, "{\"error\":\"Unsupported operation\"}");
}
