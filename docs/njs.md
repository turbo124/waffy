# Test Waffy with Nginx JavaScript

This experimental driver applies IP blocks to a running Nginx instance. PHP sends changes over a local Unix socket. Each HTTP request checks the client's binary address in shared memory. Request handling has no PHP, database or management API dependency.

## Run the lab

From the repository root, use a regular user with PHP 8.2+, the PHP cURL extension with Unix socket support, Composer, Bash, `flock`, IPv4 and IPv6 loopback. The helper also uses `curl`, `sha256sum` and `dpkg-deb`.

```sh
composer install
examples/njs/fetch-nginx
vendor/bin/phpunit examples/njs/LiveTest.php
php examples/njs/bench.php
php examples/njs/scale.php --size=4096 --quick --runs=1 --seconds=1
```

The fetch helper targets **Ubuntu 24.04 amd64**. It downloads official Nginx 1.30.9 and njs 1.0.3 packages, verifies pinned checksums and extracts them under the ignored `examples/njs/.runtime/` directory. It leaves the system Nginx service and package database alone. Run it once.

On another Linux installation, skip the fetch step and export absolute paths to a matching Nginx binary and [HTTP njs module](https://nginx.org/en/docs/njs/install.html) with QuickJS, shared dictionaries and state files. Use paths without spaces. The lab has been tested on the pinned pair.

```sh
export NGINX_BIN=/usr/sbin/nginx
export NJS_MODULE=/usr/lib/nginx/modules/ngx_http_js_module.so
```

The live tests and benchmarks start their own two-worker instances with temporary directories and ephemeral loopback ports. They stop those instances on completion. Neither touches the interactive demo. The default `vendor/bin/phpunit` suite still runs without Nginx.

## Try a block

Start the interactive site in one terminal. Ctrl+C stops it. Set `WAFFY_LAB_PORT` to choose another port.

```sh
examples/njs/run
```

In a second terminal at the repository root, run each command separately. These addresses apply only to the lab. Do not block loopback on a live server.

```sh
examples/njs/waffy status
curl --noproxy '*' -i http://127.0.0.1:18080/       # 200
examples/njs/waffy block 127.0.0.1
curl --noproxy '*' -i http://127.0.0.1:18080/       # 403
curl --noproxy '*' -i http://127.0.0.1:18080/drop   # curl error 52, Nginx 444
curl --noproxy '*' -i 'http://[::1]:18080/'         # IPv6 still allowed
examples/njs/waffy unblock 127.0.0.1
examples/njs/waffy temporary 10 ::1
examples/njs/waffy list
curl --noproxy '*' -i 'http://[::1]:18080/'         # 403, then 200 after ten seconds
```

For a batch, run `examples/njs/waffy block 192.0.2.1 2001:db8::/48`. The `replace` command overwrites the whole demo list. Use `examples/njs/waffy clear --confirm` to reset it. The demo can retain entries across restarts. Its socket and state files live in `examples/njs/.runtime/run/`. To use a fresh lab, set `WAFFY_LAB_DIR` in both terminals to a new, dedicated absolute directory with a short path.

## Connect PHP or Laravel

Standalone PHP can use the client directly or pass it to `Waffy` in place of the file backend.

```php
use Turbo124\Waffy\Njs;
use Turbo124\Waffy\Waffy;

$client = new Njs(realpath('examples/njs/.runtime/run') . '/waffy.sock');
$waffy = new Waffy(nginx: $client);
$waffy->addDeny('192.0.2.1');
$client->addMany(['192.0.2.2', '2001:db8::/48'], ttlSeconds: 300);
$client->removeMany(['192.0.2.1', '192.0.2.2']);
$entries = $client->getDenyList();
$status = $client->status();
```

For Laravel, run the test application as the same local user and supply the absolute socket path. Rebuild any cached configuration.

```dotenv
WAFFY_DRIVER=nginx
WAFFY_NGINX_DRIVER=njs
WAFFY_NJS_SOCKET=/absolute/path/to/waffy/examples/njs/.runtime/run/waffy.sock
```

Resolve `Waffy::class` for the standard single-address and clear operations. Resolve `Njs::class` for batching, temporary bans, status or replacement. Calling `Deny::class` directly always selects the file driver. `WAFFY_NGINX_RELOAD`, `WAFFY_NGINX_DROP` and other file settings do not affect njs. The [test configuration](../examples/njs/nginx.conf) chooses the HTTP action.

The existing `both` option also selects this Nginx backend when configured. That mode makes real Cloudflare changes first and retains its partial-failure semantics. Keep `WAFFY_DRIVER=nginx` for local experiments. Direct njs methods only change the local list.

## How the prototype works

- [Njs.php](../src/Njs.php) normalizes IPs and CIDRs. The wire key is the masked network in hexadecimal, a slash and its prefix length. Hosts use /32 or /128. A temporary block lasts 1 to 31,536,000 whole seconds. Re-adding a key resets its deadline. Zero on the wire means permanent.
- [waffy.js](../nginx/waffy.js) checks only the prefix lengths present for the client's family. Every worker checks absolute expiry on lookup. An exact removal leaves a covering network in force.
- For incremental edits, a bounded shared dictionary holds the previous decisions for changed keys. Readers use those decisions during publication and retry if the revision marker changes. The writer journals affected index positions in memory to undo exceptions. No full copy is needed to block or unblock one IP.
- [table.js](../nginx/table.js) maps a key to its deadline and position. A reverse index doubles as a minimum heap ordered by expiry. This gives paginated enumeration and makes the next expired entry immediately accessible. Status uses the stored count after reclaiming due items. Reclamation uses at most 128 removals per socket call. The PHP client continues pending sweeps automatically.
- Full replacement builds the other dictionary in chunks. The server checks the upload ID, offset, canonical keys, expected total, digest and base revision. Only a complete replacement can switch the active slot. A newer incremental update invalidates a pending replacement. Re-read current state and merge it before starting another replacement.

### Limits and upgrades

The demo still defaults to **4,096 unique entries**. For an isolated capacity trial, set `WAFFY_LAB_LIMIT` before starting the lab. The launcher reserves two dictionaries, each sized at 2 MiB plus 512 bytes per configured entry rounded up to whole MiB. The limit of one million in the launcher is experimental. Leave room for Nginx, PHP, the index, persisted state and temporary allocations. Use a fresh directory when changing the size.

The indexed format uses new `v2-*.json` state files. **Export any original demo list before switching versions.** The new lab starts empty without its own state files. The original CLI list export includes addresses only, so record any temporary deadlines separately. Upgrade the PHP client, njs files and configuration together. The lab's old generated files and the system service are never used as authoritative input.

### Private interface

| Private endpoint | Purpose |
| --- | --- |
| `GET /v1/health` | Handler availability and njs version |
| `GET /v1/status` | Active revision, publication time in epoch milliseconds, live count, configured limit, capacity and free page bytes for the active slot |
| `GET /v1/entries` | Return keys and a continuation offset and cursor. Discard an incomplete export on revision change. |
| `PUT /v1/entries` | Add or update up to 4,096 keys per edit |
| `DELETE /v1/entries` | Remove exact keys, up to 4,096 per edit |
| `PUT /v1/snapshot` | Stage and commit a full replacement through the PHP client |

Incremental bodies use JSON such as `{"keys":["c0000201/32"],"ttl":60}`. The public PHP methods `replaceDenyList()` and `clearDenyList()` handle the staged upload protocol. Use replacement only with the complete desired list. Each PHP replacement materializes all normalized keys in memory. Avoid passing a list of one million addresses through a web request.

A busy writer or conflicting revision returns HTTP 409. Capacity overflow returns 507. After a timeout, verify status and contents before retrying. **Anyone who can access the socket can replace the entire list.** Keep the private directory at mode 0700 and the management handler off TCP listeners.

## Benchmarks and limitations

`php examples/njs/bench.php` is the original sequential smoke test. Each case warms up with 100 requests and times 2,000 keep-alive requests. The [concurrent benchmark report](njs-scale-results.md) includes reproducible commands, before-and-after measurements and limits on interpretation.

This is a single-host experiment. A graceful restart is tested. State files are independent, and an in-memory journal cannot recover a terminated process. The management lock expires after 30 seconds. Never depend on this prototype for stalled-writer recovery, durable policy ordering or distributed delivery. A proxied deployment also needs verified [real client IP configuration](https://nginx.org/en/docs/http/ngx_http_realip_module.html).
