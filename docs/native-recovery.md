# Durable policy and automatic recovery for native Nginx

Use this opt-in mode to restore one Nginx host automatically after its shared memory disappears. SQLite holds the desired policy on persistent local storage. A PHP publisher monitors a private Unix socket. Nginx continues to make IP decisions in memory.

**Startup behaviour matters.** With `waffy_policy` configured, the filter returns 503 on protected requests until it accepts a complete snapshot. An explicitly initialized empty policy can allow traffic. If storage or the publisher becomes unavailable during normal operation, Nginx keeps its last active policy and continues expiring entries. New decisions wait for recovery. A cold instance stays unavailable without a valid policy.

## Run the recovery drill

Follow the [native build instructions](native.md#reproduce-the-lab) first. Rebuild the module for this version. Install PDO SQLite in the PHP CLI and in any process writing policy changes. Use a new private directory on persistent local storage.

```sh
native/build
vendor/bin/phpunit tests/NativePolicyTest.php
vendor/bin/phpunit examples/native/RecoveryTest.php

mkdir -m 700 "$HOME/.waffy-lab"
db="$HOME/.waffy-lab/policy.sqlite"
bin/waffy-policy init "$db" 4096
bin/waffy-policy block "$db" demo-1 127.0.0.1
bin/waffy-policy temporary "$db" demo-2 300 ::1
examples/native/run --managed "$db"
```

The lab starts its own Nginx and watcher and stops both on Ctrl+C. In another terminal, check the private instance. Use loopback blocks only in this lab.

```sh
db="$HOME/.waffy-lab/policy.sqlite"
socket="$PWD/examples/njs/.runtime/managed/waffy.sock"
curl --noproxy '*' -i http://127.0.0.1:18080/           # 403 after recovery
bin/waffy-policy status "$db"
curl --noproxy '*' --unix-socket "$socket" http://localhost/v1/health
```

Stop and start the lab again with the same `--managed` command. The IPv4 ban remains and the IPv6 ban retains its original deadline. Skip `init` on restart. To unblock IPv4 and wait for verification, run

```sh
bin/waffy-policy unblock "$db" demo-3 127.0.0.1
bin/waffy-policy sync "$db" "$socket"
curl --noproxy '*' -i http://127.0.0.1:18080/           # 200
```

Use `block` and `unblock` for one or more entries, `temporary` for a TTL in seconds, `replace` for an entire nonempty list, and `clear REQUEST_ID --confirm` for an intentional empty list. Set `WAFFY_ACTOR` and `WAFFY_REASON` to include audit context. Keep the same request ID and arguments when retrying an operation. A repeated ID returns the original receipt even after a subsequent renewal or removal. A different payload using that ID is rejected. Each new logical change requires a new ID.

## Laravel and standalone PHP

Use `vendor/bin/waffy-policy` in an application installed through Composer. Use `bin/waffy-policy` in this checkout. Initialize the database explicitly and configure the matching zone and watcher as described below.

```dotenv
WAFFY_DRIVER=nginx
WAFFY_NGINX_DRIVER=managed
WAFFY_POLICY_PATH=/var/lib/waffy/policy.sqlite
WAFFY_NATIVE_SOCKET=/run/waffy/native.sock
```

Rebuild cached configuration. The common `Waffy` methods use `ManagedNative` to record a change and synchronously reconcile it. A delivery exception can occur **after** durable acceptance. Inspect the receipt and retry delivery. With `WAFFY_DRIVER=both`, the existing Cloudflare operation still runs first. This recovery mechanism covers only the local native zone.

For caller-supplied request IDs, expiry and bulk operations, use `NativePolicy`. Laravel can inject both services. Standalone PHP can construct them directly.

```php
use Turbo124\Waffy\Native;
use Turbo124\Waffy\NativePolicy;

$policy = new NativePolicy('/var/lib/waffy/policy.sqlite');
$target = new Native('/run/waffy/native.sock');

$receipt = $policy->blockMany(
    ['192.0.2.1', '2001:db8::/48'],
    requestId: 'incident-831-block-1',
    ttlSeconds: 3600,
    actor: 'incident-worker',
    reason: 'Temporary incident response',
);

$recorded = $policy->status();           // Durable state and last confirmation
$live = $policy->reconcile($target);     // Optional immediate delivery
$runtime = $target->status();            // Fresh observation from Nginx
```

`unblockMany`, `replaceDenyList` and `clearDenyList` also require a request ID. Methods on `NativePolicy` accept work while Nginx is offline. They return the request ID, revision, acceptance time and absolute expiry in Unix milliseconds. Zero expiry means permanent. The watcher retries delivery. A later accepted revision can supersede earlier pending work. `status()` on the policy reads the last saved delivery result. Use a live check for current readiness. The native export lists addresses without expiry, so it cannot substitute for a policy backup.

## Configure an isolated host

1. Create a dedicated persistent directory accessible only to trusted policy writers. Run `waffy-policy init /var/lib/waffy/policy.sqlite 4096` once. It creates a 0600 database and prints a 32-character policy ID. Existing paths are refused. For migration, populate the new policy from an authoritative list **before** enabling traffic. Do not use an empty initialization as a replacement for a missing database.
2. In the [native Nginx configuration](native.md#module-configuration), put `waffy_policy YOUR_32_HEX_ID;` next to `waffy_zone waffy 2m 4096;` in `http`. Use the actual ID and the same capacity as SQLite. Keep `waffy_api` on a dedicated Unix listener. The demo config is generated from [this template](../examples/native/nginx.conf). Changing ownership, name, memory or capacity requires a new instance or a drained cold restart. A matching graceful reload retains the active list.
3. Give the publisher access to the socket, database, SQLite journal files and adjacent publisher lock. The policy ID identifies a database. Unix permissions control access. A process with socket access is privileged. Keep the database and writer credentials out of web roots and restrict the audit history like other IP data.
4. Arrange for the service manager to restart Nginx and the watcher independently. When a stale socket can survive a crash, run `waffy-policy prepare-socket /run/waffy/native.sock` once under the exclusive Nginx startup lock, before starting the master. On Linux the helper checks a dedicated, access-restricted directory and removes only an unchanged socket that refuses a connection. It refuses active listeners, symlinks, regular files and uncertain results. Avoid running this check during a reload.
5. Run `waffy-policy watch /var/lib/waffy/policy.sqlite /run/waffy/native.sock` continuously. It checks the active identity every second and backs off to five seconds after errors. A single `sync` performs an immediate attempt and exits nonzero on failure. The watcher can start before Nginx. It retries an unavailable socket or database without creating a policy.
6. Keep the host drained until the private `/v1/health` returns 200, `ready` is true, the active policy ID and revision match SQLite, and controlled requests confirm both expected outcomes. Probe real content routes. Nginx rewrite-phase returns can finish before the preaccess filter executes. Monitor the watcher, storage space, pending revisions, errors, socket permissions and the age of unresolved changes. A healthy active zone can continue serving a previous revision during an outage.

Example systemd service for an application using the Composer executable. Adjust the paths, runtime user and socket permissions to the host. Keep the Nginx service under its own supervisor.

```ini
[Unit]
Description=Waffy native policy publisher
After=local-fs.target

[Service]
Type=simple
User=waffy
UMask=0077
ExecStart=/usr/bin/php /srv/app/vendor/bin/waffy-policy watch /var/lib/waffy/policy.sqlite /run/waffy/native.sock
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
```

## Recovery guarantees and boundaries

- **Commit.** A [SQLite write transaction](https://sqlite.org/lang_transaction.html) records normalized networks, absolute deadlines, entry versions, actor, reason, request fingerprint and audit payload. It advances the desired revision while leaving the last confirmed revision unchanged. The difference is the pending delivery. The workload uses [WAL](https://sqlite.org/wal.html) and [FULL synchronization](https://sqlite.org/pragma.html#pragma_synchronous) on local storage. Keep all processes on one host and avoid shared network filesystems.
- **Publication.** One local file lock serializes publishers. It has no time-based lease. A process exit releases its lock. Never delete or replace a live lock file. A contiguous update of up to 4,096 keys can apply against its exact predecessor. A missed revision, full replacement or cold start uses a complete snapshot. The publisher checks database integrity and row count, then reads the same SQLite snapshot twice in bounded chunks. The manifest includes deadlines. Nginx checks chunk order, uniqueness, count and digest before switching the active table.
- **Concurrent edits.** If writes advance the desired revision during staging, the publisher discards the stale upload and rebuilds the latest revision while serializing writers. Writers may encounter SQLite's busy timeout during a large rebuild. Retry using the same request ID. Reconciliation refuses a mismatched identity, newer live revision or divergent live history. The default direct client cannot mutate a managed zone.
- **Expiry.** Native lookups ignore expired entries immediately. The next policy write prunes expired database rows under the write transaction. Rehydration skips expired entries and keeps each remaining deadline. Keep the host clock synchronized.
- **Interruption.** A failed acknowledgement leaves the last confirmed revision unchanged. The next attempt observes Nginx and confirms a matching revision and token without replaying the edit. A cold restart triggers full recovery even when SQLite says delivery succeeded earlier. If a worker dies with an interrupted shared mutation, the managed zone rejects traffic and discards the suspect tables on the next status check so a verified snapshot can restore service.

## Backup and disaster recovery

Create a separate backup in a protected directory on persistent storage. Use a fresh path on each run.

```sh
bin/waffy-policy backup "$db" "$HOME/.waffy-lab/backup-001.sqlite"
```

The command uses [SQLite VACUUM INTO](https://www.sqlite.org/lang_vacuum.html#vacuuminto), enables WAL on the separate copy, checks integrity and row count and prints the copied policy status. Use only a successfully completed backup. Copying a live database file alone can lose [committed WAL transactions](https://sqlite.org/wal.html#the_wal_file). Backups include IPs and audit metadata. Schedule and protect backups according to the site's retention requirements. The audit table grows with accepted changes.

If the database is missing or damaged, preserve the running zone, pause writers and the watcher, and investigate the volume. Restore the newest known good copy in a separate private directory. Check identity and revision, account for any changes accepted since the backup, then point the application and watcher at the recovered database. Run `sync` and verify live decisions before reopening traffic. Never force an older backup over a newer running revision. A cold zone has no independent history, so an operator must establish backup freshness. There is no automatic failover to an older backup.

## Reproduce the measurements

Run `php examples/native/recovery.php --size=4096` with the lab prerequisites. The script builds a dedicated policy, publishes it, renews a temporary block, stops both Nginx workers and starts a fresh instance and watcher. It samples a blocked address every 10 ms until the first 403. Every earlier sample must return 503. The script verifies the active token, revision, count and expiring entry.

| Entries | Initial database writes | First publication | Cold start to first 403 | Earlier 503 probes |
| ---: | ---: | ---: | ---: | ---: |
| 4,096 | 39 ms | 23 ms | 278 ms | 11 |
| 100,000 | 592 ms | 373 ms | 610 ms | 43 |
| 1,000,000 | 6,424 ms | 3,330 ms | 3,975 ms | 363 |

[Raw measurements](benchmarks/recovery.jsonl) are single observations on the [native lab host](native-results.md). The million-entry fixture used around 226 MiB peak PHP memory for import. These are local measurements. They exclude system boot, remote routing and the polling delay of an already-running watcher. Separate live tests kill an isolated single-process Nginx, restart a stopped publisher, interrupt an acknowledgement and save an unblock during a 100,000-entry upload. Production qualification still requires real service-manager drills, filesystem failure tests, sustained workloads and recovery on each target platform.
