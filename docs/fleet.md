# Operating IP policy across Nginx origins and Cloudflare

This is an opt-in release candidate for IP addresses and CIDRs. It requires a single controller with local SQLite storage. Existing direct Waffy drivers retain their synchronous API. A direct write can succeed before a bouncer has seen it. Use `Fleet` for durable acceptance and per-destination verification. Never use both writers for the same list or CrowdSec decision namespace.

## Deployment model

- Run one process per target on the controller. Each process uses an independent local lock, retry schedule, remote identity, operation ID and verified revision. One unavailable target leaves others free to progress. A backup controller needs fencing and a restored database before taking over. Network filesystems and concurrent controllers are unsupported.
- Each Nginx origin has a **dedicated LAPI**, a unique stream bouncer, a second read-only bouncer key for inventory and a machine login for changes. Reserve `origin=waffy` and `scenario=waffy/ip-ban` exclusively. The origin worker removes any owned entry absent from desired state, including on its first pass. Start with empty instances or import the complete existing policy before enrollment.
- Reach each LAPI and management listener over loopback. For remote nodes, provision authenticated encrypted tunnels with pinned endpoints, a separate pair of loopback ports per origin and no public binds. Keep the tunnel host single-tenant. Local processes can read the management API. Do not expose it on the public server, through a catch-all proxy, or on a shared namespace.
- Cloudflare uses one dedicated IP list with a single writer. Verify the account quota and supported CIDRs before choosing the common policy limit. The 100,000 limit belongs to the bouncer. Configure a WAF rule referencing the list on the intended zones. An API verification proves list contents. Verify the rule action separately on a staging hostname.
- The durable store uses the same schema and mutation API as `NativePolicy`. Use a distinct file for fleet work. The native socket's delivered cursor is independent. Query `Fleet::status($name)` or `waffy-fleet status` for fleet delivery.

## Prepare the origin

For signed releases, offline enrollment, canary deployments and automatic recovery use the [managed bouncer guide](bouncer-deployment.md). The commands below cover the older, supervised checksum-based installer. Keep the two installation roots separate.

Install the Nginx modules and upstream Lua dependencies from the [CrowdSec guide](crowdsec.md). The fork's `lib` directory goes first on `lua_package_path`. Use the four separate shared zones shown there. Bundle the entire fork, pin its digest in a trusted release channel and retain the previous package and configuration. A checksum from the same untrusted download cannot establish provenance.

```sh
# In the lua-cs-bouncer checkout, on the build host
bin/waffy-bouncer build /tmp/waffy-bouncer.tgz

# On a drained origin with the installer supplied independently
install -d -m 0755 /opt/waffy-bouncer
waffy-bouncer stage /opt/waffy-bouncer /tmp/waffy-bouncer.tgz "$EXPECTED_SHA256"
waffy-bouncer bootstrap /opt/waffy-bouncer 1.0.0-rc.1
```

Use a root-owned directory readable by Nginx workers. Keep credentials outside the artifact. Retain upstream initialization, stream and metrics hooks. Include [management.conf](../examples/fleet/management.conf) inside `http` and run the access handler on each protected virtual host. The module's policy API is opt-in. The lab's synthetic client header, unfiltered routes and diagnostics must stay out of the deployment.

```nginx
lua_package_path "/opt/waffy-bouncer/current/lib/?.lua;/var/lib/crowdsec/lua/lib/?.lua;;";
# Inside each protected server or location
access_by_lua_block { require("crowdsec").Allow(ngx.var.remote_addr) }
```

Use the paths from your distribution for the upstream modules. Review real client address handling for every trusted proxy, including Cloudflare. Confirm direct access to the origin follows the intended network policy. Check for early responses and location overrides that skip the access handler.

Start one canary with these additional bouncer settings and its individual URL and key.

```ini
ENABLED=true
MODE=stream
BOUNCING_ON_TYPE=ban
UPDATE_FREQUENCY=1
STREAM_REQUEST_TIMEOUT=60000
SNAPSHOT_INTERVAL=1800
STALE_AFTER=60
STALE_ACTION=serve
SHADOW_MODE=true
```

1. Start a fresh master after initial installation, a zone layout change, a change of mode or a storage-incompatible release. Keep the previous protection in place. Validate with `nginx -t`.
2. In shadow mode an IP denial or unavailable lookup increments the corresponding shadow counter and allows the request through the IP layer. AppSec operates independently. Verify shadow hits with known probes. The fleet reports `shadow` and withholds delivery credit.
3. Set `SHADOW_MODE=false` on the canary. Reload it, wait for fresh verification and check real 200 and 403 responses from controlled source addresses. Check both IP families, a covering prefix and an adjacent allowed address. Repeat per origin before increasing traffic.
4. On a warm stream failure, `serve` retains the last published decisions until their individual expirations. `reject` returns HTTP 503 when the threshold is reached. Cold enforcement returns 503 before initial publication. Select the outage behavior deliberately and drain on sustained readiness failures. Periodic snapshots repair missed deltas. Zero disables periodic snapshots. Stagger large refreshes across origins.

For compatible upgrades, stage a new, unique release first. Activation moves the symlink atomically, tests the configuration, reloads and checks the running release, a new policy version, freshness and the expected shadow setting. Add `--shadow` for a shadow instance. A failed activation restores the previous package and attempts another validated reload. Inspect errors and keep the origin drained if recovery cannot be confirmed. The installer does not replace your Nginx configuration or service manager. After interruption, compare `current` and `previous` with the actual listener before resuming.

```sh
waffy-bouncer activate /opt/waffy-bouncer "$NEW_RELEASE" --port 19080
waffy-bouncer rollback /opt/waffy-bouncer --port 19080
```

## Controller and Laravel

Install PHP with PDO SQLite. Limit access to the policy directory, its backups and the worker configuration. The [target factories](../examples/fleet/targets.php) use separate worker environments. Adjust ports to the authenticated tunnels. Use the [systemd template](../examples/fleet/waffy-fleet@.service) with one protected `/etc/waffy/NAME.env` file per worker. The service can also run as a long-lived container with persistent local storage, one writer per destination and the same network isolation.

```sh
db=/var/lib/waffy/fleet.sqlite
targets=/etc/waffy/targets.php
bin/waffy-policy init "$db" 100000
bin/waffy-policy block "$db" ticket-123 192.0.2.70 2001:db8:8::/64
bin/waffy-fleet watch "$db" "$targets" canary
# From another shell
bin/waffy-fleet status "$db" "$targets" canary
bin/waffy-policy temporary "$db" ticket-124 3600 192.0.2.71
bin/waffy-policy unblock "$db" ticket-125 192.0.2.70
bin/waffy-policy backup "$db" /protected/backup.sqlite
```

The watch process polls local revisions and deadlines every second while idle and repeats remote verification every minute. `sync` performs one pass. Exit 0 indicates a current destination, 2 indicates pending or degraded delivery, and 1 indicates a worker failure. Start additional named workers only after staging. A status read is fresh for at most 120 seconds. A new revision or elapsed deadline invalidates it immediately. Audit time uses UTC milliseconds. Keep clocks synchronized. On recovery, restore the original policy ID, retain the destination rows and verify every origin and the Cloudflare list again.

Set `WAFFY_FLEET_PATH` in Laravel to this controller's local database. In a multi-host application, queue requests to the controller. Give the web tier no LAPI or Cloudflare credentials. Use a stable, unique change ID for each logical mutation and retain it across retries.

```php
use Turbo124\Waffy\Fleet;

$fleet = app(Fleet::class);
$receipt = $fleet->policy->blockMany(['192.0.2.70'], 'incident-842', 3600, 'incident-worker');
$status = $fleet->status('east');
$confirmed = $status['current'] && $status['delivered'] >= $receipt['revision'];
```

A later revision can supersede an earlier ban. The example confirms progress through the receipt. Use a controlled request to check effective behavior. Each pass compares desired state to the current remote inventory. No remote calls hold a database write transaction. Partial changes remain visible during reconciliation. There is no simultaneous cross-provider commit.

### Delivery semantics

- The origin worker renews permanent decisions using four-hour leases when less than two hours remain. Temporary bans use the remaining lifetime, with a three-second verification tolerance for clock and rounding effects. Shortening a longer decision requires removing and reissuing it, so a failed write can temporarily leave it absent. Allowlist preflight can reject a batch. A stopped controller cannot renew leases.
- A pass sends up to ten batches of 1,000 additions or up to 100 individual removals. Clearing the entire desired policy uses a single ownership-filtered LAPI delete. A subsequent pass checks the actual LAPI inventory, Nginx active count, version and exact key lifetimes across all batches. A missing key, a stale stream or a changing version prevents verification. Keep other feeds out of this stream because extra active keys also prevent verification.
- The edge worker pages through the entire list, preserves unrelated entries, refuses conflicting ownership and deletes by item ID. It tags entries with `waffy:<policy-id>`. Cloudflare [list operations](https://developers.cloudflare.com/waf/tools/lists/lists-api/endpoints/) are asynchronous. The worker persists the operation ID, polls to completion, then reads the contents again. A lost submission response triggers a fresh inventory before retry. Honor [provider rate limits](https://developers.cloudflare.com/waf/tools/lists/lists-api/) and monitor backoff. No fleet operation uses full-list replacement. A separate writer can race the inventory check and overwrite a comment, so enforce exclusive write access.
- Edge TTLs require reconciliation. During an outage an expired Cloudflare entry can outlive its deadline. An active ban can outlive the intended use of the list. Keep an independent, audited procedure to disable the staging rule or remove a confirmed owned entry if urgent. Removing a worker alone leaves remote entries in place.

## Monitoring

Scrape `/metrics` over the private listener. `/status` exposes version, release, active count at last sync, capacity, free shared-memory pages, most recent success and duration, last error category and counters. Free pages do not include process heap or fragmentation within partly used pages. Monitor worker and LAPI memory, CPU, process restarts, disk space and actual allow/deny probes separately.

Install [alert rules](../examples/fleet/alerts.yml) with a scrape job named `waffy`. Schedule [collect](../examples/fleet/collect) every 15 seconds as the controller user, passing a writable node_exporter textfile directory and all enrolled target names. Monitor the exporter and file modification time as well. For `capacity` or `memory` alarms, keep the last good policy, reduce the source policy or drain and resize the zones, then wait for a successful snapshot. For a stuck Cloudflare job, inspect the operation ID in status and confirm the account/list and credentials before intervening. Avoid clearing delivery records to silence an alert.

## Qualification

The [lab instructions](crowdsec.md) cover prerequisites. Add Linux taskset, four distinct physical cores, Python 3, Go 1.22+ and enough RAM for controller, LAPI and both policy banks. Use an unprivileged account. Do not run load tests against production.

```sh
export WAFFY_CROWDSEC_LUA_LIB="$(realpath ../lua-cs-bouncer/lib)"
php examples/crowdsec/release.php
php examples/crowdsec/fleet.php
php examples/crowdsec/fleet-scale.php
php examples/crowdsec/qualify.php --smoke
php examples/crowdsec/soak.php --smoke
# Full, multi-hour local qualification on an otherwise idle test host
examples/crowdsec/qualify-release /absolute/new-evidence-directory
```

The full runner records the package digest, environment, tests and JSON measurements. Run the bouncer repository's Test::Nginx suite separately, including the undersized-dictionary test. The runner verifies the same bundle at the beginning and end. Independently validate the canary, rollback and live Cloudflare checks for the deployment environment.

- Performance tests pin Nginx and the generator to separate physical cores. Reserve those cores externally. Randomized synthetic addresses are accepted only by the isolated local lab. The fixture has 10% CIDRs. Timed tests alternate matching plain and protected responses, with 10 seconds of warm-up, 30 seconds of measurement and seven rounds. Sizes are 0, 1k, 5k, 10k, 20k, 50k and 100k. Empty policy tests allowed traffic only. Other sizes include allowed, blocked and mixed traffic. Require zero errors, at most 5% throughput variation by sample standard deviation over mean, and under 1 ms of additional p99 latency per pair. The closed-loop saturation test includes client scheduling. CPU ticks per thousand requests measure process time. Hardware counters require separate profiling.
- The 24-hour soak offers 1,000 mixed requests per second at 99,999–100,000 entries while toggling a separate sentinel. It checks active keys, worker replacements, stale state, periodic reloads, outages and proportional memory. Require zero wrong responses, missed sends or rejected updates, under 2 seconds p99 LAPI-to-HTTP propagation, under 10 seconds cold readiness, reload and worker recovery, and no more than 10% median combined PSS growth between settled windows. Review individual time series and investigate sustained growth even when the gate passes. The separate recovery test deliberately exceeds capacity and kills only the disposable writer. Smoke profiles always report `qualified=false`.

### Live Cloudflare isolation

Use an isolated test account, a minimal list-management token, and an empty IP list named `waffy_qualification` with no referencing filters. Provide `WAFFY_TEST_CLOUDFLARE_ACCOUNT_ID`, `WAFFY_TEST_CLOUDFLARE_LIST_ID` and `WAFFY_TEST_CLOUDFLARE_TOKEN` in a protected environment. The runner checks [list metadata](https://developers.cloudflare.com/api/resources/rules/subresources/lists/methods/get/) and inventory before submitting synthetic entries. It verifies removal and leaves the durable database for audit and cleanup.

```sh
php examples/cloudflare/qualify.php --live-test-list /protected/new-test.sqlite
# Only after an interruption or cleanup failure
php examples/cloudflare/qualify.php --resume-cleanup /protected/new-test.sqlite
```

This check covers the Lists API only. Test edge enforcement separately on a controlled staging zone. Verify a known allowed and blocked source, then disable the staging rule and verify recovery before promotion.
