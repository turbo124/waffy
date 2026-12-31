#include "waffy.h"

/*
 * Allocate everything up front. Index zero is the null link. A full table
 * still has space for a complete replacement, including all expiry records.
 * The zone mutex serializes readers with publication and in-place edits.
 */
ngx_int_t
waffy_init_zone(ngx_shm_zone_t *zone, void *old)
{
    waffy_conf_t *conf = zone->data, *prev = old;
    ngx_slab_pool_t *pool = (ngx_slab_pool_t *) zone->shm.addr;
    waffy_state_t *s;
    waffy_table_t *t;
    uint32_t i, slots = conf->limit + 1;

    conf->pool = pool;
    if (prev || zone->shm.exists) {
        if (prev && (prev->policy.len != conf->policy.len || (conf->policy.len &&
            ngx_memcmp(prev->policy.data, conf->policy.data, conf->policy.len)))) {
            ngx_log_error(NGX_LOG_EMERG, zone->shm.log, 0,
                          "waffy: cannot change policy ownership during reload");
            return NGX_ERROR;
        }
        s = pool->data;
        if (!s || s->limit != conf->limit) {
            ngx_log_error(NGX_LOG_EMERG, zone->shm.log, 0,
                          "waffy: changing capacity requires a new zone");
            return NGX_ERROR;
        }
        conf->state = s;
        return NGX_OK;
    }

    s = ngx_slab_calloc(pool, sizeof(*s));
    if (s == NULL) {
        goto full;
    }
    s->limit = conf->limit;
    for (i = 0; i < 2; i++) {
        t = &s->tables[i];
        t->buckets = 1;
        while (t->buckets < conf->limit) {
            t->buckets *= 2;
        }
        t->heads = ngx_slab_calloc(pool, sizeof(uint32_t) * t->buckets);
        t->entries = ngx_slab_alloc(pool, sizeof(waffy_entry_t) * slots);
        t->heap = ngx_slab_alloc(pool, sizeof(uint32_t) * slots);
        if (!t->heads || !t->entries || !t->heap) {
            goto full;
        }
    }
    conf->state = pool->data = s;
    return NGX_OK;

full:
    ngx_log_error(NGX_LOG_EMERG, zone->shm.log, 0,
                  "waffy: insufficient zone memory for %uD entries", conf->limit);
    return NGX_ERROR;
}

void
waffy_reset(waffy_table_t *t)
{
    t->count = t->expiring = 0;
    ngx_memzero(t->heads, t->buckets * sizeof(uint32_t));
    ngx_memzero(t->prefixes, sizeof(t->prefixes));
    ngx_memzero(t->used, sizeof(t->used));
}

void
waffy_mask(waffy_key_t *key)
{
    unsigned n = key->bits / 8, rem = key->bits % 8;
    if (rem) {
        key->addr[n++] &= (u_char) (0xff << (8 - rem));
    }
    ngx_memzero(key->addr + n, sizeof(key->addr) - n);
}

/* Return the link pointing to this key, or the empty link for insertion. */
static uint32_t *
find_link(waffy_table_t *t, waffy_key_t *key)
{
    uint32_t hash = ngx_murmur_hash2((u_char *) key, sizeof(*key));
    uint32_t *link = &t->heads[hash & (t->buckets - 1)];
    while (*link && ngx_memcmp(&t->entries[*link].key, key, sizeof(*key))) {
        link = &t->entries[*link].next;
    }
    return link;
}

ngx_int_t
waffy_match(waffy_table_t *t, const waffy_key_t *address, uint64_t now)
{
    uint32_t i, index;
    waffy_key_t key;
    uint64_t deadline;

    for (i = 0; i < t->used[address->v6]; i++) {
        key = *address;
        key.bits = t->lengths[key.v6][i];
        if (key.bits != (key.v6 ? 128 : 32)) {
            waffy_mask(&key);
        }
        index = *find_link(t, &key);
        if (index) {
            deadline = t->entries[index].deadline;
            if (!deadline || deadline > now) {
                return 1;
            }
        }
    }
    return 0;
}

/* Min-heap of expiring indices. Each entry tracks its own position so a
 * renewal or a removal costs O(log expiring), with no abandoned deadlines. */
static void
heap_set(waffy_table_t *t, uint32_t pos, uint32_t index)
{
    t->heap[pos] = index;
    t->entries[index].heap_pos = pos;
}

static void
heap_place(waffy_table_t *t, uint32_t pos, uint32_t index)
{
    uint64_t deadline = t->entries[index].deadline;
    uint32_t child;
    while (pos > 1 && t->entries[t->heap[pos / 2]].deadline > deadline) {
        heap_set(t, pos, t->heap[pos / 2]);
        pos /= 2;
    }
    while ((child = pos * 2) <= t->expiring) {
        if (child < t->expiring && t->entries[t->heap[child + 1]].deadline
                                    < t->entries[t->heap[child]].deadline) {
            child++;
        }
        if (t->entries[t->heap[child]].deadline >= deadline) {
            break;
        }
        heap_set(t, pos, t->heap[child]);
        pos = child;
    }
    heap_set(t, pos, index);
}

static void
set_deadline(waffy_table_t *t, uint32_t index, uint64_t deadline)
{
    waffy_entry_t *entry = &t->entries[index];
    uint32_t pos = entry->heap_pos;
    entry->deadline = deadline;
    if (deadline) {
        heap_place(t, pos ? pos : ++t->expiring, index);
    } else if (pos) {
        entry->heap_pos = 0;
        t->expiring--;
        if (pos <= t->expiring) {
            heap_place(t, pos, t->heap[t->expiring + 1]);
        }
    }
}

static void
erase_entry(waffy_table_t *t, uint32_t *link)
{
    uint32_t index = *link, i;
    waffy_entry_t *entry = &t->entries[index], *last = &t->entries[t->count];
    u_char family = entry->key.v6, bits = entry->key.bits;
    u_char *lengths = t->lengths[family];

    if (--t->prefixes[family][bits] == 0) {
        for (i = 0; i < t->used[family]; i++) {
            if (lengths[i] == bits) {
                lengths[i] = lengths[--t->used[family]];
                break;
            }
        }
    }
    set_deadline(t, index, 0);
    *link = entry->next;
    /* Compact the export array, repairing both references to the moved key. */
    if (entry != last) {
        *find_link(t, &last->key) = index;
        if (last->heap_pos) {
            t->heap[last->heap_pos] = index;
        }
        *entry = *last;
    }
    t->count--;
}

ngx_int_t
waffy_sweep(waffy_state_t *state, uint64_t now)
{
    waffy_table_t *t = &state->tables[state->active];
    uint32_t n = 0;
    waffy_entry_t *first;
    while (t->expiring) {
        first = &t->entries[t->heap[1]];
        if (first->deadline > now) {
            break;
        }
        if (n++ == WAFFY_SWEEP) {
            return NGX_AGAIN;
        }
        erase_entry(t, find_link(t, &first->key));
        state->sweep++;
    }
    return NGX_OK;
}

/* Caller validates and de-duplicates the entire batch before locking. No
 * operation after preflight can fail or require an allocation. */
ngx_int_t
waffy_edit(waffy_table_t *t, uint32_t limit, waffy_key_t *keys,
    uint32_t count, uint64_t deadline, ngx_flag_t remove, ngx_flag_t append)
{
    uint32_t i, added = 0, *link;
    waffy_key_t *key;
    waffy_entry_t *entry;

    if (!remove) {
        for (i = 0; i < count; i++) {
            if (!*find_link(t, &keys[i])) {
                added++;
            } else if (append) {
                return NGX_HTTP_CONFLICT;
            }
        }
        if (added > limit - t->count) {
            return 507;
        }
    }
    for (i = 0; i < count; i++) {
        key = &keys[i];
        link = find_link(t, key);
        if (remove) {
            if (*link) {
                erase_entry(t, link);
            }
            continue;
        }
        if (!*link) {
            *link = ++t->count;
            entry = &t->entries[*link];
            entry->key = *key;
            entry->next = entry->heap_pos = 0;
            if (t->prefixes[key->v6][key->bits]++ == 0) {
                t->lengths[key->v6][t->used[key->v6]++] = key->bits;
            }
        }
        set_deadline(t, *link, deadline);
    }
    return NGX_OK;
}
