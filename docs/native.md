# Native Nginx IP filtering

**Experimental, single-host MVP.** Build a loadable HTTP module for the pinned Nginx binary, run a private two-worker instance and control it from PHP or Laravel. The file driver remains the default. Native enforcement runs entirely in Nginx. It has no per-request dependency on PHP, JavaScript or a database.

**Choose the operating mode before deployment.** The direct driver below starts empty after a full restart and allows traffic. [Managed mode](native-recovery.md) stores the policy in SQLite, gates protected requests with 503 during cold recovery and automatically republishes the desired revision. See the [measurements](native-results.md) before choosing a capacity.

## Reproduce the lab

Run as an ordinary user from the repository root. The pinned setup targets Ubuntu 24.04 amd64 with PHP 8.2+ and cURL Unix socket support, Composer, GCC, Make, Bash, curl, tar, flock, dpkg-deb, OpenSSL development files, PCRE2 and zlib development files, and the json-c runtime. Enable IPv4 and IPv6 loopback. Use a checkout path without spaces.

```sh
composer install
examples/njs/fetch-nginx
native/build
vendor/bin/phpunit examples/native/NativeTest.php
examples/native/run
```

The download helper extracts Nginx 1.30.9 and njs 1.0.3 into `examples/njs/.runtime/`. The native demo itself does not load njs. The build script verifies pinned archives, extracts json-c headers locally if needed on the lab platform and runs `make modules`. The artifact is `native/.build/ngx_http_waffy_module.so`. No system installation, privileged command or service restart is involved.

The demo listens on loopback port 18080. Set `WAFFY_LAB_PORT` or `WAFFY_LAB_LIMIT` before starting it to change the port or capacity. The CLI uses `examples/njs/.runtime/native/waffy.sock`. To change its directory, set `WAFFY_LAB_DIR` in both terminals to a dedicated private directory with mode 0700. The tests and benchmarks use their own ephemeral directories and ports.

In a second terminal, try these **lab-only** changes. Never block loopback on a live host.

```sh
examples/native/waffy status
curl --noproxy '*' -i http://127.0.0.1:18080/       # 200
examples/native/waffy block 127.0.0.1
curl --noproxy '*' -i http://127.0.0.1:18080/       # 403
curl --noproxy '*' -i http://127.0.0.1:18080/drop   # empty reply, curl error 52
curl --noproxy '*' -i 'http://[::1]:18080/'         # 200
examples/native/waffy unblock 127.0.0.1
examples/native/waffy temporary 10 ::1
examples/native/waffy list
examples/native/waffy replace 192.0.2.1 2001:db8::/48
examples/native/waffy clear --confirm
```

Ctrl+C stops the demo. Restarting it creates an empty zone at revision zero.

## PHP and Laravel

Set the driver's socket to the absolute path of the private listener. For the demo, substitute the absolute lab path above. Rebuild any cached Laravel configuration.

```dotenv
WAFFY_DRIVER=nginx
WAFFY_NGINX_DRIVER=native
WAFFY_NATIVE_SOCKET=/run/waffy/native.sock
```

Inject `Turbo124\Waffy\Waffy` for common add, remove and clear operations. With `WAFFY_DRIVER=both` those operations also update Cloudflare, which runs first. Inject `Turbo124\Waffy\Native` for local batches, TTLs, full replacements, exports and statistics. Direct native calls only affect the host that owns the socket.

```php
use Turbo124\Waffy\Native;

$client = new Native('/run/waffy/native.sock'); // or app(Native::class)
$client->addDeny('192.0.2.1', ttlSeconds: 300);
$client->addMany(['198.51.100.2', '2001:db8::/48']);
$client->removeMany(['192.0.2.1', '198.51.100.2']);
$client->replaceDenyList(['203.0.113.0/24', '2001:db8::/48']);
$addresses = $client->getDenyList();
$stats = $client->status();
```

A write returns true after acknowledgement or throws. Check the list and revision after a timeout before retrying. Re-adding a host with a TTL renews it. Omitting the TTL makes it permanent until removal or process restart. An exact removal leaves any covering network in force. Exports contain addresses without deadlines and cannot restore the original expiry times. Use `clearDenyList()` to explicitly publish an empty policy.

## Module configuration

The [working template](../examples/native/nginx.conf) runs unprivileged. For another Nginx distribution build a separate module against matching source, ABI, platform and build options. Inspect `nginx -V` and the vendor's module build process. Nginx documents [dynamic module build options](https://nginx.org/en/docs/configure.html) and [load_module](https://nginx.org/en/docs/ngx_core_module.html#load_module). A compatible build can load a separate shared object. The pinned lab artifact is specific to the tested binary. Pair upgrades and rollback with the corresponding module, and validate the pair with `nginx -t` in isolation. The lab accepts `NGINX_BIN` and `WAFFY_NATIVE_MODULE` as absolute overrides. Four-way comparisons also require `NJS_MODULE`.

For a compatible source tree with json-c and OpenSSL headers, the module build takes this form. Adjust configure flags to the target package.

```sh
./configure --with-compat --add-dynamic-module=/absolute/path/to/waffy/native
make modules
```

Example fragment for an isolated staging instance with a pre-created, access-restricted socket directory and an existing content handler.

```nginx
load_module /absolute/path/to/ngx_http_waffy_module.so;

# Inside http {}
waffy_zone waffy 2m 4096;

server {
    listen unix:/run/waffy/native.sock;
    client_max_body_size 256k;
    client_body_buffer_size 256k;
    location /v1/ { waffy_api; }
}

server {
    listen 127.0.0.1:18080;
    listen [::1]:18080;
    waffy_filter deny;
    location / { root /srv/waffy-test; }
    location /drop/ { waffy_filter drop; root /srv/waffy-test; }
}
```

- `waffy_zone NAME SIZE LIMIT` declares one shared policy per HTTP instance. An undersized zone fails startup. A graceful reload preserves a matching zone. Changing its name, size or limit on reload is rejected. A separate `nginx -t` process cannot see the running master's zone. Check the master log and verify worker turnover.
- `waffy_filter off|deny|drop` is inherited from server to location and defaults to off. Deny returns 403. Drop closes the HTTP request using [Nginx 444](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html#return), after the connection has reached Nginx. Use a network firewall for packet filtering.
- The hook runs during [HTTP preaccess](https://nginx.org/en/docs/dev/development_guide.html#http_phases). A rewrite-phase `return` can end a request earlier. Review redirects, early responses, internal redirects and any custom error handlers. Test the actual protected content path. The demo uses `try_files` for this reason.
- The module reads the effective connection address. Use distinct IPv4 and IPv6 listeners. IPv4-mapped IPv6 addresses remain IPv6 keys. Behind a proxy, configure [real IP handling](https://nginx.org/en/docs/http/ngx_http_realip_module.html) at HTTP or server scope for verified upstream addresses only. Confirm the effective address before enabling enforcement.
- `waffy_api` requires a dedicated Unix listener. Restrict its directory and socket to the Nginx process and the trusted writer. Any process with access can replace or clear the entire list. Keep the management server separate from public routes. The module checks the actual listener family and rejects TCP.

## Storage, updates and limits

The [store](../native/store.c) preallocates two tables in shared memory. Each holds a dense entry array, a hash index for canonical binary networks and a min-heap for expiry. Lookup probes only prefix lengths present in the client's address family. More distinct lengths can increase lookup cost. A zone mutex protects lookups, counters, edits and publication across workers. Readers ignore expired entries immediately. Management requests reclaim expired entries in groups of 128. The client handles a `sweeping` response by repeating the request.

The default limit is 4,096 entries. The implementation caps it at 1,000,000 unique networks or hosts. One CIDR counts as one entry. The lab reserves 1 MiB plus 112 bytes per configured entry rounded up to a MiB. This includes room for both generations. On the tested build each table needs a 40-byte entry and a 4-byte expiry index per slot plus 4 bytes per hash bucket. Bucket count rounds up to a power of two. The remaining zone covers allocator and table metadata.

The [Unix API](../native/api.c) accepts the same wire keys as njs, with 8 or 32 lowercase hex digits in network byte order followed by `/` and a decimal prefix. Host bits must be zero. For example `c0000200/24` denotes `192.0.2.0/24`. TTL is an integer in seconds, with zero for permanent entries and a maximum of 31,536,000.

| Operation | Behaviour |
| --- | --- |
| `GET /v1/status`, `/v1/metrics`, `/v1/health` | Shared JSON statistics. Check revision and desired count independently of liveness. `capacity` and `freePagesBytes` are zone bytes and unallocated page bytes. `available` counts unused entry slots. `allowed` and `blocked` count filter decisions. |
| `GET /v1/entries` | Pages of 512 keys. Follow `next` as `offset` with the returned `cursor`. A change or expiry during export requires restarting the read. |
| `PUT` or `DELETE /v1/entries` | Send `keys` and `ttl`. Each batch accepts 1–4,096 keys. Validation and capacity checks precede the edit. A full table accepts renewals and removals. |
| `PUT /v1/snapshot` | The SDK sends a manifest, ordered chunks of up to 512 keys, then a commit. A second upload supersedes the first. A successful incremental edit invalidates any pending upload. The server checks ID, count, order, expiry and chained SHA-256 digest before swapping tables. |

Request bodies must fit the 256 KiB in-memory buffer. Invalid input returns 400, stale exports and conflicting uploads return 409, and capacity exhaustion returns 507. The active revision survives these failures. Replacement TTL starts at the beginning of the upload. For direct mode, serialize writers and keep a durable source of truth elsewhere. If a worker dies while the shared mutation flag is set, the module returns 503 after lock recovery. Drain the host, restart it, republish from trusted state and verify it before restoring traffic.

## Before any production rollout

The tested boundary is a local two-worker lab. Qualify crash recovery, durable replay with original deadlines, trusted proxy routing, representative prefix distributions, high worker counts, host-level access controls, sustained load and ABI-specific upgrade and rollback procedures first. The [IP filtering roadmap](ip-filtering-roadmap.md) tracks recovery and release work. Keep a separately validated fallback ready and avoid simultaneous writers to the same policy.
