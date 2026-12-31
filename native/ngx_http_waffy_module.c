#include "waffy.h"

typedef struct {
    ngx_uint_t action;
} waffy_location_t;

static ngx_conf_enum_t actions[] = {
    { ngx_string("off"),  0 },
    { ngx_string("deny"), NGX_HTTP_FORBIDDEN },
    { ngx_string("drop"), NGX_HTTP_CLOSE },
    { ngx_null_string, 0 }
};

/* Nginx normally creates an empty zone on a name or size change. Reject
 * such reloads before new workers can serve traffic without the policy. */
static ngx_int_t
check_previous_zone(ngx_cycle_t *old, ngx_str_t *name, size_t size, uint32_t limit)
{
    ngx_list_part_t *part;
    ngx_shm_zone_t *zones;
    ngx_uint_t i;
    waffy_conf_t *prev;

    if (old == NULL) {
        return NGX_OK;
    }
    for (part = &old->shared_memory.part; part; part = part->next) {
        zones = part->elts;
        for (i = 0; i < part->nelts; i++) {
            if (zones[i].tag != &ngx_http_waffy_module) {
                continue;
            }
            prev = zones[i].data;
            if (prev->limit != limit || zones[i].shm.size != size
                || zones[i].shm.name.len != name->len
                || ngx_memcmp(zones[i].shm.name.data, name->data, name->len)) {
                return NGX_ERROR;
            }
        }
    }
    return NGX_OK;
}

static char *
configure_zone(ngx_conf_t *cf, ngx_command_t *cmd, void *data)
{
    waffy_conf_t *conf = data;
    ngx_str_t *v = cf->args->elts;
    ssize_t bytes = ngx_parse_size(&v[2]);
    ngx_int_t limit = ngx_atoi(v[3].data, v[3].len);

    if (conf->zone) {
        return "is duplicate";
    }
    if (!v[1].len || bytes < (ssize_t) (16 * ngx_pagesize)
        || limit < 1 || limit > WAFFY_MAX) {
        return "requires a name, at least 16 pages and a limit of 1..1000000";
    }
    conf->limit = (uint32_t) limit;
    if (check_previous_zone(cf->cycle->old_cycle, &v[1], bytes, conf->limit) != NGX_OK) {
        return "cannot change zone name, size or limit during reload";
    }
    conf->zone = ngx_shared_memory_add(cf, &v[1], bytes, &ngx_http_waffy_module);
    if (conf->zone == NULL) {
        return NGX_CONF_ERROR;
    }
    conf->zone->init = waffy_init_zone;
    conf->zone->data = conf;
    return NGX_CONF_OK;
}

static char *
configure_api(ngx_conf_t *cf, ngx_command_t *cmd, void *data)
{
    ngx_http_core_loc_conf_t *loc;
    loc = ngx_http_conf_get_module_loc_conf(cf, ngx_http_core_module);
    if (loc->handler) {
        return "requires a dedicated location";
    }
    loc->handler = waffy_api;
    return NGX_CONF_OK;
}

static ngx_command_t commands[] = {
    { ngx_string("waffy_policy"), NGX_HTTP_MAIN_CONF|NGX_CONF_TAKE1,
      ngx_conf_set_str_slot, NGX_HTTP_MAIN_CONF_OFFSET,
      offsetof(waffy_conf_t, policy), NULL },
    { ngx_string("waffy_zone"), NGX_HTTP_MAIN_CONF|NGX_CONF_TAKE3,
      configure_zone, NGX_HTTP_MAIN_CONF_OFFSET, 0, NULL },
    { ngx_string("waffy_filter"), NGX_HTTP_SRV_CONF|NGX_HTTP_LOC_CONF|NGX_CONF_TAKE1,
      ngx_conf_set_enum_slot, NGX_HTTP_LOC_CONF_OFFSET,
      offsetof(waffy_location_t, action), actions },
    { ngx_string("waffy_api"), NGX_HTTP_LOC_CONF|NGX_CONF_NOARGS,
      configure_api, NGX_HTTP_LOC_CONF_OFFSET, 0, NULL },
    ngx_null_command
};

static ngx_int_t
filter_request(ngx_http_request_t *r)
{
    waffy_location_t *loc;
    waffy_conf_t *conf;
    waffy_state_t *state;
    waffy_key_t key;
    ngx_int_t result = NGX_DECLINED;
    struct sockaddr *sa = r->connection->sockaddr;

    loc = ngx_http_get_module_loc_conf(r, ngx_http_waffy_module);
    if (!loc->action) {
        return NGX_DECLINED;
    }
    ngx_memzero(&key, sizeof(key));
    switch (sa->sa_family) {
    case AF_INET:
        ngx_memcpy(key.addr, &((struct sockaddr_in *) sa)->sin_addr, 4);
        break;
#if (NGX_HAVE_INET6)
    case AF_INET6:
        key.v6 = 1;
        ngx_memcpy(key.addr, &((struct sockaddr_in6 *) sa)->sin6_addr, 16);
        break;
#endif
    default:
        return NGX_HTTP_SERVICE_UNAVAILABLE;
    }

    conf = ngx_http_get_module_main_conf(r, ngx_http_waffy_module);
    state = conf->state;
    ngx_shmtx_lock(&conf->pool->mutex);
    if (state->editing || state->damaged || (conf->policy.len && !state->revision)) {
        /* Never serve unverified memory during recovery. */
        result = NGX_HTTP_SERVICE_UNAVAILABLE;
    } else if (waffy_match(&state->tables[state->active], &key, waffy_now())) {
        state->blocked++;
        result = loc->action;
    } else {
        state->allowed++;
    }
    ngx_shmtx_unlock(&conf->pool->mutex);
    return result;
}

static ngx_int_t
install_filter(ngx_conf_t *cf)
{
    ngx_http_handler_pt *handler;
    ngx_http_core_main_conf_t *main;
    waffy_conf_t *conf;
    conf = ngx_http_conf_get_module_main_conf(cf, ngx_http_waffy_module);
    if (!conf->zone) {
        ngx_conf_log_error(NGX_LOG_EMERG, cf, 0, "waffy_zone is required");
        return NGX_ERROR;
    }
    if (conf->policy.data && (conf->policy.len != 32
        || strspn((char *) conf->policy.data, "0123456789abcdef") != 32)) {
        ngx_conf_log_error(NGX_LOG_EMERG, cf, 0, "waffy_policy requires a 32-digit lowercase hex ID");
        return NGX_ERROR;
    }
    if (!conf->policy.data) {
        ngx_str_set(&conf->policy, "");
    }
    main = ngx_http_conf_get_module_main_conf(cf, ngx_http_core_module);
    handler = ngx_array_push(&main->phases[NGX_HTTP_PREACCESS_PHASE].handlers);
    if (!handler) {
        return NGX_ERROR;
    }
    *handler = filter_request;
    return NGX_OK;
}

static void *
create_conf(ngx_conf_t *cf)
{
    return ngx_pcalloc(cf->pool, sizeof(waffy_conf_t));
}

static void *
create_location(ngx_conf_t *cf)
{
    waffy_location_t *loc = ngx_pcalloc(cf->pool, sizeof(*loc));
    if (loc) {
        loc->action = NGX_CONF_UNSET_UINT;
    }
    return loc;
}

static char *
merge_location(ngx_conf_t *cf, void *parent, void *child)
{
    waffy_location_t *prev = parent, *loc = child;
    ngx_conf_merge_uint_value(loc->action, prev->action, 0);
    return NGX_CONF_OK;
}

static ngx_http_module_t module_ctx = {
    NULL, install_filter,
    create_conf, NULL,
    NULL, NULL,
    create_location, merge_location
};

ngx_module_t ngx_http_waffy_module = {
    NGX_MODULE_V1,
    &module_ctx, commands, NGX_HTTP_MODULE,
    NULL, NULL, NULL, NULL, NULL, NULL, NULL,
    NGX_MODULE_V1_PADDING
};
