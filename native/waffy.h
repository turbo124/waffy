#ifndef WAFFY_H
#define WAFFY_H

#include <ngx_config.h>
#include <ngx_core.h>
#include <ngx_http.h>

#define WAFFY_MAX 1000000
#define WAFFY_BATCH 4096
#define WAFFY_PAGE 512
#define WAFFY_SWEEP 128

/* Network byte order. IPv4 keys have twelve zero padding bytes. */
typedef struct {
    u_char addr[16];
    u_char v6;
    u_char bits;
} waffy_key_t;

typedef struct {
    uint64_t deadline;
    uint32_t next;
    uint32_t heap_pos;
    waffy_key_t key;
} waffy_entry_t;

typedef struct {
    uint32_t count, expiring, buckets;
    uint32_t *heads, *heap;
    waffy_entry_t *entries;
    uint32_t prefixes[2][129];
    u_char lengths[2][129], used[2];
} waffy_table_t;

typedef struct {
    u_char id[32], digest[64], hash[64];
    u_char token[32];
    uint64_t revision;
    uint32_t expected;
    uint64_t deadline;
} waffy_upload_t;

typedef struct {
    waffy_table_t tables[2];
    waffy_upload_t upload;
    uint32_t active, limit;
    uint64_t revision, published, sweep, allowed, blocked;
    u_char token[33];
    ngx_flag_t damaged;
    ngx_atomic_t editing;
} waffy_state_t;

typedef struct {
    ngx_shm_zone_t *zone;
    ngx_slab_pool_t *pool;
    waffy_state_t *state;
    uint32_t limit;
    ngx_str_t policy;
} waffy_conf_t;

extern ngx_module_t ngx_http_waffy_module;
ngx_int_t waffy_init_zone(ngx_shm_zone_t *zone, void *old);
ngx_int_t waffy_api(ngx_http_request_t *r);
void waffy_mask(waffy_key_t *key);
ngx_int_t waffy_match(waffy_table_t *table, const waffy_key_t *address, uint64_t now);
void waffy_reset(waffy_table_t *table);
ngx_int_t waffy_edit(waffy_table_t *table, uint32_t limit, waffy_key_t *keys,
    uint32_t count, uint64_t deadline, ngx_flag_t remove, ngx_flag_t append);
ngx_int_t waffy_sweep(waffy_state_t *state, uint64_t now);

static ngx_inline uint64_t
waffy_now(void)
{
    ngx_time_t *tp = ngx_timeofday();
    return (uint64_t) tp->sec * 1000 + tp->msec;
}

#endif
