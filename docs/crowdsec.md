# Nginx and CrowdSec IP filtering

For durable IP policy across origins, see the [fleet controller, release and monitoring guide](fleet.md) and [local qualification results](fleet-results.md). The direct driver below remains available independently.

This experimental driver targets one Linux origin with a dedicated CrowdSec Local API (LAPI). Waffy submits time-limited IPv4 and IPv6 bans. LAPI stores decisions in SQLite. The [official Nginx bouncer](https://docs.crowdsec.net/u/bouncers/nginx/) periodically pulls decisions into a Lua shared dictionary and enforces HTTP 403 before the application runs. The request path uses the local cache. This setup covers IPs and networks only. It runs without AppSec, log ingestion, reputation feeds, Cloudflare, or kernel firewall changes.

For a list of individual hosts, see the [stock and customized bouncer comparison at 10,000 IPs](crowdsec-compare-10000.md) and [stock settings](crowdsec-stock-10000.md). The [capped bouncer measurements](crowdsec-capped-results.md) and the [upstream baseline](crowdsec-results.md) cover other sizes and workloads. The managed native driver remains the stronger candidate for high-throughput IP filtering and durable policy owned by Waffy.

## Run the end-to-end check

Use an unprivileged Ubuntu 26.04 amd64 account with build-essential, libpcre2-dev, zlib1g-dev, Composer development dependencies, PHP CLI with curl and POSIX, curl, tar, dpkg-deb, IPv6 loopback and procfs. Run these commands from the repository root.

```sh
composer install
examples/crowdsec/fetch
php examples/crowdsec/check.php
php examples/crowdsec/bench.php 4096 2
php examples/crowdsec/writes.php
```

The fetch script verifies SHA-256 digests and unpacks the pinned upstream releases and Ubuntu packages under `examples/crowdsec/.runtime`. It builds matching NDK and Lua modules under `.runtime/resolute` for the official nginx.org binary. It never runs package installers. Use the [managed deployment guide](bouncer-deployment.md) for production setup. The lab creates temporary credentials, an SQLite database, private configuration and unprivileged loopback listeners. It starts CrowdSec with `-no-cs -no-capi` and a separate Nginx prefix. Each script stops both processes and deletes the temporary directory on normal exit or exception. The downloaded runtime remains available for repeat runs.

The [live check](../examples/crowdsec/check.php) boots Laravel, registers Waffy's provider, and exercises add, exact removal, clear, CIDRs, allowlists, expiry and a Local API outage. It checks responses on both Nginx workers using actual loopback source addresses. The [lab configuration](../examples/crowdsec/Lab.php) includes unfiltered comparison routes and expensive diagnostic endpoints. Keep the entire lab private.

## Test the capped Lua bouncer

The lab uses the pinned official bouncer by default. To load the modified
`lua-cs-bouncer` checkout alongside Waffy, point the lab at its complete
`lib` directory. The override applies only to the disposable lab.

```sh
export WAFFY_CROWDSEC_LUA_LIB="$(realpath ../lua-cs-bouncer/lib)"
php examples/crowdsec/check.php
php examples/crowdsec/recovery.php
for size in 10000 20000 60000 100000; do
    php examples/crowdsec/bench.php "$size" 2 > "/tmp/waffy-$size.json"
done
php examples/crowdsec/summary.php /tmp/waffy-{10000,20000,60000,100000}.json
```

The modified library enforces **100,000 normalized active hosts or CIDRs**
per stream policy across all matching origins. Waffy's alert limit remains
1,000 addresses. LAPI accepts writes independently of the bouncer. On an
oversized snapshot or delta the last complete policy continues to serve,
subject to TTLs. The freshness guard reports pending. Reduce the active
source list or narrow the filters to recover. Avoid sizing routine imports
at the ceiling if other writers or feeds also publish decisions.

`recovery.php` deliberately exceeds the cap in its private LAPI, verifies
rejection of a delta and a full snapshot, removes the excess and verifies
automatic recovery. It stops only the disposable Nginx master's verified
writer child and tests scenario-filter changes with graceful reloads.
Run on Linux with procfs and PHP POSIX support.

At 100,000 entries the paced test submits renewals of existing IPv4 hosts.
Those samples measure request behaviour and write acknowledgements at
capacity. They cannot establish activation time for an already blocked IP.
Use the 96,667-entry profile to test 3,333 distinct additions up to the
ceiling. The historical million-entry measurements used the official
library and are outside the current lab's supported sizes.

### Deploying the modified library

Install the entire modified library ahead of the official library on
`lua_package_path` and keep the upstream runtime dependencies. Configure
the following zones inside `http`. The values match the lab. Measure peak
memory during full refreshes before choosing production sizes.

```nginx
lua_shared_dict crowdsec_cache 1m;
lua_shared_dict crowdsec_decisions 192m;
lua_shared_dict crowdsec_metrics 2m;
lua_shared_dict crowdsec_captcha 4m;
```

Use a drained, fresh Nginx master when changing the library or zone layout.
Validate the config and test an allowed and a blocked address before routing
traffic. With the modified library, cold traffic receives HTTP 503 until
a complete policy is published. After that, a connection outage leaves the
current policy usable until individual deadlines expire. Monitor the age
of `last_refresh` independently of the `startup` flag. A successful LAPI write
alone does not confirm that an address is blocked.


## Connect an existing local deployment

1. Use a dedicated LAPI instance or reserve Waffy's decision identifiers exclusively. Give Nginx a bouncer API key for reads. Give a trusted queue worker its own [machine login and password](https://docs.crowdsec.net/docs/local_api/authentication/) for writes. Machine credentials can delete decisions across LAPI. The application filters provide no authorization boundary. Protect the worker, its environment and the Laravel config cache.
2. Install compatible NDK and HTTP Lua modules and the official bouncer for your Nginx distribution. Keep the upstream initialization and worker timers. Configure `ENABLED=true`, `API_URL=http://127.0.0.1:8080`, `MODE=stream` and `BOUNCING_ON_TYPE=ban`. Supply the bouncer's own `API_KEY` via its private configuration file. Size `lua_shared_dict crowdsec_cache` and test cold sync, memory, polling, log volume and expiry under realistic load. The lab sets `UPDATE_FREQUENCY=1` and `STREAM_REQUEST_TIMEOUT=60000`. These values were chosen for the experiment.
3. Check that every protected location runs the bouncer access handler. Early Nginx rewrite returns and more specific access handlers can skip it. Configure [real client IPs](https://nginx.org/en/docs/http/ngx_http_realip_module.html) only for trusted upstream proxies. Validate configuration with `nginx -t` and use a drained canary with known blocked and allowed probes before admitting traffic.
4. Set the Laravel configuration below and supply the machine password from a secret store. Use the actual machine name and the local port. Waffy accepts HTTP on literal `127.0.0.1` or `[::1]` only. It disables redirects and proxies. The writer and LAPI must share a network namespace.

```dotenv
WAFFY_DRIVER=nginx
WAFFY_NGINX_DRIVER=crowdsec
WAFFY_CROWDSEC_URL=http://127.0.0.1:8080
WAFFY_CROWDSEC_MACHINE=waffy
WAFFY_CROWDSEC_SECONDS=14400
```

Set `WAFFY_CROWDSEC_PASSWORD` separately. Resolve `Turbo124\Waffy\Waffy` for the common API. Resolve `Turbo124\Waffy\CrowdSec` directly for bounded batches, or use the standalone PHP client.

```php
use Turbo124\Waffy\CrowdSec;

$client = new CrowdSec('http://127.0.0.1:8080', $machine, $password, 14400);
$client->addMany(['192.0.2.17', '2001:db8:abcd::/48']);
$client->removeDeny('192.0.2.17');
```

## Direct driver semantics and rollout limits

- A successful write acknowledges a LAPI alert. Enforcement follows on a later poll. The writer normalizes and deduplicates each batch of 1–1,000 addresses. A reported allowlist match rejects the whole batch. The preflight and write are separate operations. Serialize allowlist and ban changes when ordering matters.
- Bans default to four hours. Repeated calls can create multiple decisions. There is no permanent policy, renewal scheduler, exactly-once delivery or transactional replacement. Reconcile uncertain outcomes before retrying. Cloudflare entries persist separately if `WAFFY_DRIVER=both`.
- Removal uses the exact normalized value. Removal and clear both filter by `origin=waffy`, `scenario=waffy/ip-ban` and `type=ban`. All applications sharing these tags share ownership. A covering network or a decision from another source can keep a host blocked. Check effective enforcement independently.
- The unmodified official bouncer can serve an allowed response before receiving its first snapshot. The lab's `/guarded` route returns 503 until the pinned bouncer sets its internal `startup` key to false. This version-specific signal cannot prove completeness, freshness or adequate cache capacity. Keep a restarting origin drained until independent canaries pass. Rehearse an empty cache, API outage and full restart before rollout.
- During a warm LAPI outage existing decisions can still expire. Monitor polling errors, decision counts, memory, cache eviction messages, blocked and allowed probes, and write failures. Define when to drain a stale origin. Keep the previous enforcement path available during cutover and restore it if those checks fail. No automatic fallback is included.
