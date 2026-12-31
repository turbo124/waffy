# IP filtering roadmap, phases 4–6

**Proposed release scope.** Block, unblock, expire and reconcile IPv4 and IPv6 hosts and CIDRs. Cover standalone PHP and Laravel, Nginx native, njs and file drivers and Cloudflare IP lists. Defer Phase 3 and all request inspection. Preserve the existing direct API and make durable management opt-in.

**Proposed first release candidate.** One Nginx host with a tested file-based fallback. Compare native and njs recovery before selecting the dynamic driver. Qualify Cloudflare, combined operation and multiple origins independently. Keep the 4,096-entry njs limit until the next size passes the tests below. One million entries remains an experimental capacity. A smaller proven limit is a valid release outcome.

## Phase 4 — Measure and scale

**Native milestones 1–3 completed in the lab.** The [dynamic module and socket client](native.md) now support live IP enforcement, incremental edits and staged replacements. The [comparison and limits](native-results.md) include one million entries. Single-host cold-start recovery is covered below. Production qualification remains open.

**Initial njs experiment.** See the [measurements and driver decision](njs-scale-results.md). Incremental updates and staged replacement are implemented in the njs lab. Larger experiments establish research limits only. The original qualification criteria remain below.

### 4.1 Establish a baseline before changing the engine

The [concurrent harness](../examples/njs/scale.php) extends the [sequential benchmark](../examples/njs/bench.php) and [live tests](../examples/njs/LiveTest.php). A separate process sends traffic while the writer removes, re-adds and renews a single entry in a full list.

| Experiment | Cases | Evidence to save |
| --- | --- | --- |
| Decisions | Seeded IPv4, IPv6, mixed prefixes, boundary addresses, overlapping networks, duplicate hosts and expired entries | Compare every sampled decision with an independent reference matcher. Check exact removal while a broader block remains. |
| Steady traffic | Plain Nginx, native `geo` and njs. Same inputs, worker counts and response types. Separate hits, misses and mixed traffic. | Throughput, p50/p95/p99 latency, errors, worker CPU, private memory and shared memory. Record hardware, versions, seed and concurrency. |
| Changes under load | Start at 1 and 32 concurrent clients. Compare idle, 1 and 10 changes/second, a 1,000-entry batch, simultaneous expiries and full replacement. | Time from submission to observed enforcement on every worker, longest request delay, busy responses, retries and peak memory. |
| Capacity | Start empty, then 1,000 and 4,096. After 4.2 try 10k, 50k, 100k, 500k and 1M in order. Test capacity plus one each time. | Maximum passing size per workload, peak bytes per entry including staging, cold start and recovery duration. Stop at the first failed tier. |

Use isolated local instances. Keep a permanently blocked and a permanently allowed probe running throughout each change. Record timing for changing addresses separately so valid old and new revisions can be distinguished. Save machine-readable results and a short comparison for every run.

### 4.2 Remove the full rebuild from ordinary writes

The baseline copied the active dictionary on every mutation, enumerated entries on status reads and used two 2 MiB data zones. The [incremental engine](../nginx/waffy.js) now has a [reverse index](../nginx/table.js) and a temporary overlay of old decisions during writes. The [lab configuration](../examples/njs/nginx.conf) retains the 256 KiB request limit.

1. Make status independent of list enumeration. Expose revision, capacity, last successful publication and expiry accounting. Page exports against a fixed revision.
2. Prototype a bounded set of changes over an immutable snapshot. Look up additions, removals and expiries for each relevant prefix before consulting the snapshot. Removing a host must still allow a covering CIDR to match. Publish prefix metadata together with its changes. Compare with the current implementation using 4.1.
3. Build replacement snapshots in bounded chunks. Validate generation, expected count and digest before activation. Preserve changes committed during the build. Reject incomplete, stale or oversized snapshots without disturbing the current revision. Bound work per worker invocation, including cleanup. Apply backpressure before running out of memory.
4. Measure actual memory requirements including both generations, pending changes and PHP serialization. Publish sizing guidance for each passing tier. If njs misses a target, compare batching and native `geo` at the same update rate before considering a native module.

### 4.3 Decide what to support

Use these provisional targets for a healthy local njs deployment. Revisit them after the baseline runs.

- Zero incorrect stable decisions, silent evictions or partial publications. Capacity rejection leaves the active revision intact.
- Under concurrent updates, less than 1 ms additional p99 request latency versus plain Nginx at equal offered load. Measure maximum throughput separately against the earlier 5% loss target.
- Under one second p99 for a single host block or unblock to reach every local worker. Record full replacement timings separately.
- Repeat each qualifying run three times. Publish misses alongside passes. Record the supported list size, prefix mix, update rate, hardware and measured throughput together.

For file deployments, measure one render, validation and graceful reload per changed batch, including activation delay. For Cloudflare, measure batch size, request count and completion time within the test account's limits. Record end-to-end propagation separately for each provider.

## Phase 5 — Recover reliably

**Single-host native implementation.** [Durable policy storage and recovery](native-recovery.md) covers local SQLite acceptance, request receipts, audit history, pending delivery, absolute expiry, incremental updates and automatic restoration. The lab tests interrupted publication, an unconfirmed acknowledgement, concurrent writers, abrupt Nginx termination and verified backups. Shared SQL, njs recovery, other providers, fleets and production qualification remain open.

| Work package | Implementation and acceptance test |
| --- | --- |
| 5.1 Durable IP policy | Store canonical entries, absolute UTC expiry, entry version, audit history, request IDs and pending deliveries in one transaction. Start with local SQLite. Qualify a shared SQL store for concurrent workers. A repeated request returns its original receipt. A stale expiry task cannot remove a renewal. Replaying a snapshot preserves each entry's original deadline. |
| 5.2 Local recovery | Replace reliance on the 30-second njs writer lock with a single publisher and revision checks. A paused writer must never overwrite a newer publication or release another writer's lock. Recover from missing or inconsistent state files using the durable policy. Keep a fresh host out of rotation until verified. Test abrupt termination before and after activation. |
| 5.3 File recovery | Journal pending activation before replacing the file. Handle a false callback, failed configuration test, disk error and interrupted reload. Retry activation when file bytes already match. Verify the running revision and recover the last known good include. |
| 5.4 Cloudflare recovery | Batch changes, persist operation IDs, resume polling, honour throttling and reconcile ambiguous writes before retrying. Verify complete pagination and list ownership before removal. Test lost responses and delayed completions. Require a dedicated live test list and zone for release qualification. |
| 5.5 Combined and fleet delivery | Track desired, delivered and verified revisions per target. Serialize updates per physical list or origin. Continue healthy targets during outages. Reconcile after missed notifications, worker replacement or late completion. Verify a three-origin deployment with one disconnected node. |
| 5.6 Operational safeguards | Protect management, health and trusted proxy ranges against overlapping blocks. Validate the originating IP for direct and proxied deployments. Require a revision-bound preview for destructive bulk changes. Restrict socket and file access to trusted writers. Alert on drift, expiry lag, stale targets and rejected publications. |

**Mandatory recovery drill.** Disconnect one origin. Block an address at revision 41. Stop the worker after Cloudflare accepts it and before Nginx updates. Unblock at 42. Deliver jobs in the order 42, 41, 42 and complete the old remote operation late. Restore the offline origin. All targets must converge to 42, preserve unrelated blocks and report partial status until verified. Repeat with the final decision reversed and with a renewed temporary ban. Never treat an unavailable store as an empty list.

## Phase 6 — Qualify and release

1. **Automate verification.** Run Composer validation and audit, PHPStan level 9, standalone PHP 8.2+ tests, supported Laravel 12 and 13 combinations, real file and njs integration tests, and recovery drills. Exercise package discovery, cached configuration, queued workers and upgrades from existing files. Keep live Cloudflare tests isolated from pull requests.
2. **Qualify each deployment.** Run a proposed 24-hour staging soak at the claimed capacity with mixed traffic and updates. Include worker restarts, memory pressure, failed writes and emergency unblocks. Require no lost committed changes, unexplained memory growth or false success reports. Publish capacity, propagation and recovery measurements per profile.
3. **Rehearse cutover.** Export existing lists, compare canonical entries, approve a baseline and pause previous writers. Compare decisions without enforcing changes. Start with one controlled origin or dedicated Cloudflare test zone. Verify blocked and allowed clients before expanding. Use HTTP 403 first and verify 444 separately.
4. **Rehearse rollback.** Stop expansion on any incorrect decision, unexplained active revision or breached rollout threshold. Pause dispatch, settle in-flight updates, restore the verified baseline as a new revision and reconcile newer accepted changes. Verify every target before handing ownership back. Keep file fallback exclusive to the selected origin with one active writer.
5. **Release only proven profiles.** Ship a compatibility matrix, reproducible benchmark reports, migration and recovery instructions, example configuration and release notes. Keep unqualified combinations experimental. A failed fleet or Cloudflare qualification need not delay a proven single-origin release.
