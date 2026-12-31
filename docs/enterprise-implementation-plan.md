# Waffy enterprise implementation plan

Follow the [IP filtering roadmap](ip-filtering-roadmap.md) for the current Phase 4–6 priorities. It supersedes the delivery order below. This document remains the reference for deployment options and recovery design.

**Proposed roadmap against `7b15901`.** The [README](../README.md) describes the current implementation. The interfaces, commands and guarantees below are proposed.

Keep supervised use available. Qualify unattended Nginx, Cloudflare, combined and fleet deployments separately. The first milestone is a repeatable recovery test for a ban followed by an unban across two providers. A successful retry must leave both providers at the latest requested state, even if the first worker died halfway through.

[Deployment options](#1-choose-a-deployment) · [Recovery model](#3-make-operations-recoverable) · [Milestones](#6-delivery-sequence-and-release-gates) · [Migration](#7-migrate-and-roll-back)

## 1. Choose a deployment

Select the **targets** (`nginx`, `cloudflare`, `both`) independently from the **execution model** (direct or managed). Standalone PHP and Laravel use the same core. A target is one independently updated Cloudflare list or one independently activated Nginx instance.

| Deployment | Recommended configuration | How changes take effect | Evidence required |
| --- | --- | --- | --- |
| Standalone script, shared hosting or CI exporting a file | Direct, Nginx render only | Generate a versioned include. An operator or deployment tool installs it. | Report file creation only until the installer acknowledges activation. |
| Single Nginx host, supervised | Direct, local file, manual or explicit apply | One trusted writer batches changes, tests configuration and requests a reload. | Check the running site before declaring enforcement. |
| Single host, unattended | Managed, local SQLite on persistent disk, one worker under cron or a supervisor | Apply the latest revision locally, optionally to Cloudflare too. | Resume unfinished operations on restart and verify the active revision. |
| Cloudflare only, including serverless applications | Direct for supervised one-off work. Managed for automation with durable storage and scheduled workers. | One writer per account/list. Resume asynchronous operations in bounded invocations. | Verify list membership and check the Block rule on each protected zone separately. |
| Laravel application with multiple web and queue workers | Managed, shared PostgreSQL or MySQL, queue plus scheduled recovery | Web workers submit changes. Dedicated workers update the selected targets. | Duplicate deliveries, worker replacement and a lost queue notification must be harmless. |
| Multiple Nginx hosts, with or without Cloudflare | Managed, shared store, one local installer per host | Publish an immutable snapshot per revision. Hosts fetch, validate, apply and acknowledge individually. One central writer handles each Cloudflare list. | Track every required host. Show offline hosts as stale and catch them up on return. |
| Containers, Kubernetes or immutable machines | Managed with a local installer and writable include directory, or external deployment of generated artifacts | Render during startup and update through the process that owns Nginx. Use a rolling deployment where reload is unavailable. | Check replacement instances before admission. Record the revision on each live replica. |
| Multiple tenants, accounts, sites or regions | Named policies with disjoint resources, one authoritative writer per policy | Map each policy to explicit lists, zones, origin groups and configuration paths. Keep one write authority during regional failover. | Verify isolation, target inventory and recovery after a partition. |

**Selection rules**

- Direct mode has no database requirement. It preserves the existing synchronous API and is suitable when the caller owns ordering and repair. Keep direct `both` for compatibility with an explicit warning about partial completion.
- Managed mode is the default recommendation for automated blocking, expiry, concurrent writers, fleets and unattended `both`. A queue accelerates delivery. A periodic database scan can run the entire system without Redis or a queue broker.
- Use the host's Laravel database connection where supported, or a standalone PDO adapter. Keep Laravel, queue and storage dependencies optional for direct users. Never place a local SQLite store or the file lock on a shared network mount for fleet coordination.
- A managed ingress controller needs a supported installation or rollout hook. If nobody can install and activate an include, select Cloudflare only or report export-only status. Do not claim Nginx enforcement. HTTP 444 closes an HTTP connection. Network-level packet filtering is outside this package's scope.

## 2. Define what success means

A **policy** owns a set of canonical IPv4/IPv6 addresses and CIDRs. A **revision** is a monotonically increasing version of that set and its target configuration. Providers are projections of the policy. An incomplete read, an unavailable database or a missing file must never become an instruction to clear a list.

```mermaid
flowchart TD
    A[Standalone PHP or Laravel] --> B[Validate policy and authorize change]
    B --> C[Commit desired revision, audit and pending work]
    C --> D[Queue or scheduled dispatcher]
    D --> E[Cloudflare list worker]
    D --> F[Origin snapshot publisher]
    F --> G[Per-host Nginx installer]
    E --> H[Per-target observations and status]
    G --> H
    H --> I[Reconciler]
    I --> D
```

Expose three separate facts for each change.

| Fact | Evidence | Example |
| --- | --- | --- |
| Accepted | The managed transaction committed. | Revision 42 recorded with an operation ID. |
| Delivered | The target meets its configured delivery requirement. | Cloudflare contents confirmed, or the Nginx file installed and reload requested. An export target stops at artifact publication. |
| Enforcement observed | Independent, time-stamped runtime evidence for the specific site or zone. | A fresh Nginx connection reports revision 42 and a controlled request gives the expected result. |

Report per-target revision, phase, last observation, error category, next attempt and provider operation ID. Distinguish pending, partial, failed, superseded and unknown outcomes. Show verification as unavailable when no check is configured. Never infer that every site is protected from a list update, a signal or one healthy host. An overall success claim must name the evidence level and include every required target.

### Public contract and compatibility

- Preserve `Deny`, `Cloudflare`, `Nginx` and `Waffy` direct methods and their boolean/exception contracts. Add explicit `apply()` for unchanged files. Keep the current `WAFFY_DRIVER` values and preserve existing reload settings. Select managed operation explicitly. Refuse to configure a direct writer for a resource already under managed control.
- Add a separate managed service. `blockMany()` and `unblockMany()` accept a policy, addresses, request ID, actor and reason. Single-address methods delegate to batches. Return a receipt with operation ID and revision. `status()` reports progress. `wait()` has a caller-supplied deadline and never converts a timeout into success.
- Distinguish exact `entries()`, address coverage by desired CIDRs and observed enforcement. Removing a host leaves any covering network intact. Explain covering entries to the operator. Offer paginated reads, `plan()` for a read-only diff and `reconcile()` for repair.
- Split provider responsibilities into capability validation, observation, planning a diff, applying a batch, resuming pending work and verification. Keep Nginx rendering independent of process control. Keep provider-specific evidence and errors visible.
- Bind services through the current Laravel container in [WaffyServiceProvider](../src/WaffyServiceProvider.php). Resolve services inside job `handle()`. Queue only identifiers. Test discovery, cached configuration and two live application containers. Ship equivalent PHP entry points for cron and standalone workers.

## 3. Make operations recoverable

### Minimum durable data

| Record | Essential fields and invariants |
| --- | --- |
| Policy and targets | Tenant, policy ID, current revision, target inventory version, rules for broad blocks, protected ranges and approval limits. Enforce unique ownership of each physical account/list or host/path. |
| Entries | Policy, canonical network and prefix, optional UTC expiry, entry version, source, actor and reason. Unique per policy and network. |
| Changes and audit | Unique request ID within a policy, payload digest, expected and committed revisions, actor, timestamp, immutable diff, approval and outcome. |
| Deliveries | Policy, target, desired revision, attempt, writer lease and generation, observed revision, snapshot digest, provider ID, next attempt, error and verification timestamps. |
| Snapshots | Revision, configuration version, entry count, integrity digest and immutable content or artifact reference. Retain last known good data and a bounded recovery history. |

### Write and recovery sequence

1. Authorize the policy and validate the **entire** normalized batch against every required provider before side effects. Reject conflicting operations on the same entry, unsupported prefixes, protected-range overlaps and over-limit changes. Show network expansion in the preview. Require explicit confirmation for unusually broad ranges, large removals and clears.
2. In one short transaction, serialize changes to the policy. Check for a repeated request ID before testing revision preconditions. Return the original receipt for identical input and reject reuse with different input. Check the expected revision, update entries, append the audit event and mark affected deliveries pending. Never hold a database transaction during network calls or reloads.
3. After commit, notify workers. A scheduled scan recovers missed notifications. Group pending changes and read a consistent snapshot of the latest revision. Preserve audit history when intermediate changes are superseded. Recheck entry versions when expiring bans so an old timer cannot remove a renewal.
4. Serialize work per physical target. Claim a bounded lease with a monotonically increasing generation. Recheck ownership before writes and condition all acknowledgements on the generation and revision. Reject stale snapshots at each installer. Keep the current in-flight provider ID even when a newer revision arrives.
5. Let independent targets progress during an outage. Retry only unfinished work. A lease cannot cancel an already submitted external operation. After an ambiguous write or failover, recover its status or read back the target before submitting a new diff. Recheck again after late completions. Never replay an old ban over a newer unban.
6. Compare actual contents and runtime evidence with desired state on a schedule and on demand. Record drift even when desired state has not changed. Default to reporting unexpected external additions until an operator confirms exclusive ownership and enables pruning. Pause destructive repair on incomplete pagination, unexpected format, a large discrepancy or an unapproved empty snapshot.

**Acceptance scenario.** Revision 41 bans an IP. Cloudflare accepts it and the worker exits before Nginx changes. Revision 42 removes the IP. Another worker receives jobs 42, 41, 42. It resolves the earlier Cloudflare operation, applies the latest diff, verifies both targets and records 41 as superseded. Exercise the reverse ordering, a late remote completion, an offline origin and a partition during lease renewal. No stale worker can mark 42 complete.

### Failure decisions

| Incident | Automatic action | Operator action |
| --- | --- | --- |
| Desired state unavailable | Stop accepting managed writes and retain the last known good configuration. | Restore the store, compare revisions and resume one writer. |
| Cloudflare unavailable during a block | Apply at healthy origins, mark edge coverage pending and schedule another attempt. | Review uncovered routes if the recovery deadline passes. |
| Unblock succeeds at only some targets | Show exactly where the old block remains. Retry the outstanding targets and prioritize overdue expiry. | Use audited emergency recovery for an urgent unblock. |
| Latest snapshot is empty | Verify a committed removal of the last entry, confirmed expiry or approved clear. Halt on unexplained emptiness. | Check the audit trail before authorizing any bulk removal. |
| Retry budget exhausted | Quarantine the affected delivery, retain its operation ID and alert. Continue unrelated targets. | Correct the cause and reconcile the latest revision. |

## 4. Provider work

### Nginx

Build on [Deny](../src/Deny.php) and [Nginx](../src/Nginx.php).

1. Render sorted, deduplicated entries once per batch. Support [access rules for 403](https://nginx.org/en/docs/http/ngx_http_access_module.html) and a [geo include](https://nginx.org/en/docs/http/ngx_http_geo_module.html) with [return 444](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html). Check rule inheritance, protected locations and [trusted client address configuration](https://nginx.org/en/docs/http/ngx_http_realip_module.html) at commissioning. Reproduce the reviewed `255.255.255.255` incompatibility and reject unsupported input before publishing.
2. Keep the local lock across installation and activation with a bounded acquisition timeout. Preserve strict parsing of dedicated files. Use a same-directory temporary file, check write and flush results, preserve required permissions, verify reader access and atomically replace. Keep recovery metadata and last known good content outside the included directory.
3. Record pending activation **before** replacing the file. Test the configured binary with the same prefix and config used by the target master. Apply at most one reload per batch per master. Coordinate all includes on that master. Treat a callback returning false as a failure. Restore the prior file on a definite test failure and surface any rollback failure separately.
4. Persist the distinction between a file on disk, a requested [reload](https://nginx.org/en/docs/control.html) and a verified runtime revision. After interruption, retry pending activation even when file bytes match. On uncertain reload, inspect live state before deciding whether to reapply or restore. Revalidate and reactivate any restored configuration.
5. Offer a local-only revision check bound to the same render, plus a controlled traffic check for blocked and allowed clients. Use fresh connections and account for old workers draining. For external reloads require an acknowledgement tied to the revision. Keep unknown status visible if evidence is missing.
6. For fleets, distribute authenticated, immutable snapshots over a trusted channel. Install locally with fixed paths and fixed executable arguments. A new node fetches the current revision before serving. An offline node retains its last known good configuration, raises a stale alert and catches up before rejoining. Explicitly retire removed nodes.

### Cloudflare WAF

Refactor [Cloudflare](../src/Cloudflare.php) into a transport, list reader and resumable writer.

1. Preflight the account, dedicated list ID, list type, capacity and [supported CIDRs](https://developers.cloudflare.com/waf/tools/lists/custom-lists/). Maintain an inventory of zones expected to reference each [account-level list](https://developers.cloudflare.com/waf/tools/lists/). Operators own WAF rules. Verify effective Block rules through separate read access or controlled traffic checks. Report missing or unverified rules per zone.
2. Use [filtered reads](https://developers.cloudflare.com/api/resources/rules/subresources/lists/subresources/items/methods/list/) with canonical exact comparison for small removals. For bulk reconciliation page through a complete snapshot, detect repeated cursors, validate response shapes and map addresses to item IDs. Use bounded batches of additions and ID-based deletions. Avoid replacing or clearing an entire list during normal synchronization.
3. Persist the attempt before sending. Save the returned operation ID immediately and resume [bulk status polling](https://developers.cloudflare.com/api/resources/rules/subresources/lists/subresources/bulk_operations/methods/get/) in later invocations. If the response was lost, compare remote state after a bounded settling period. Escalate unresolved ambiguity. A poll deadline can expire while the write is still pending.
4. Budget requests across workers sharing [API quotas](https://developers.cloudflare.com/fundamentals/api/reference/limits/) and [list mutation limits](https://developers.cloudflare.com/waf/tools/lists/lists-api/). Coalesce bursts, respect `Retry-After`, use capped backoff with jitter and stop repeated retries on invalid input, missing permissions or exhausted capacity. Preserve sanitized provider error codes and correlation IDs.
5. Verify the final membership of affected entries. Periodically perform a full comparison. Separate list completion from observed enforcement at each zone. Permit recovery of an individual target without resending successful work to the others.

## 5. Operations and governance

| Control | Deliverable |
| --- | --- |
| Access | Authorize submit, inspect, approve, operate and administer per policy. Keep Cloudflare tokens and Nginx configuration privileges out of request handlers and serialized jobs. Use dedicated credentials, rotation and a trusted installer. |
| Safety | Protect management, health check and proxy ranges against overlapping CIDRs. Bind destructive approval to a preview digest and expected revision. Invalidate stale approvals. Preserve an audited emergency recovery path independent of the application. |
| Visibility | Provide PHP, CLI and Artisan equivalents for preview, status, apply, reconcile, expire, pause, resume, export and restore. Emit structured events with request and policy IDs. Keep raw IPs, reasons and tokens out of metric labels. Restrict audit access and configure retention. |
| Alerts | Measure oldest pending change, time to delivery and verification, drift count, offline hosts, expiry lag, failed reloads, quota pressure and stalled operations. Alert on sustained lag and immediately on failed recovery or cross-policy configuration conflicts. |
| Continuity | Back up the database, audit trail and snapshot history. Document credential rotation, provider outages, store restore, failed rollout and regional switchover. Freeze changes during restore, compare live state, then issue a new revision. Preserve existing protections when the store cannot be read. |

For each production deployment, publish target inventory, required evidence, expected list size, peak changes per minute, maximum acceptable lag, offline-host policy, recovery time and maximum acceptable data loss. Benchmark against those values before rollout. Measure request acceptance separately from provider propagation. Include expiry delays during outages in the operator agreement.

## 6. Delivery sequence and release gates

Each row is an independently reviewable milestone. The provider implementations can proceed in parallel after the contract and recovery model are settled.

| Order | Work and accountable discipline | Exit test |
| --- | --- | --- |
| 1. Regression fixtures | Package maintainers and QA own deterministic reproductions and backward-compatibility tests. | Reproduce the dual-writer race, unchanged-file reload gap, false callback, invalid directive and cross-container resolution. Record current direct behaviour. |
| 2. Direct mode | PHP and Laravel maintainers introduce provider interfaces, batch APIs, explicit apply, typed outcomes and isolated bindings. | Existing direct consumers work unchanged. A batch of 1,000 entries produces one file replacement and at most one reload. No unintended network calls or privileged commands in tests. |
| 3. Managed core | Persistence maintainers implement schema, transaction, idempotency, expiry, dispatcher, recovery scan and adapter contract tests. | With fake providers, the revision 41/42 scenario passes through duplicate jobs, process termination, lease expiry and lost notifications. Verify local and shared database adapters separately. |
| 4A. Origin delivery | Nginx maintainers deliver installer, activation journal, verification and restore. | Real isolated Nginx returns 403 or closes with 444 as configured, while an allowed client succeeds. Interrupt before and after rename and reload. Exercise bad configuration, missing permissions, disk errors and unchanged retries. |
| 4B. Edge delivery | API maintainers deliver resumable operations, rate limiting and zone checks. | Simulate pagination, duplicates, 429, 5xx, permanent failures, timeouts and lost responses. In a dedicated test account verify add, remove, expiry and cleanup against a controlled zone before certifying Cloudflare. |
| 5. Combined and fleet | Platform engineers deliver node inventory, snapshot distribution, version checks and isolation. | Run the acceptance scenario against both adapters. Restart or disconnect one of three origins, rotate credentials and replace a node. Healthy targets continue. Stale nodes recover. Separate tenants never affect each other's targets. |
| 6. Production qualification | Operations and QA publish support matrix, runbooks, load results and migration tools. | Exercise a sustained peak, burst, database restore, worker failover, emergency unblock and rollback in staging. Demonstrate zero lost committed changes in worker-crash tests and no false verified results. Record measured limits per profile. |

**Continuous integration.** Cover standalone PHP 8.2+ with production dependencies only, Laravel 12 compatibility and [Laravel 13 on PHP 8.3+](https://laravel.com/docs/13.x/releases). Test supported dependency floors and latest compatible releases, automatic [package discovery](https://laravel.com/docs/13.x/packages), configuration caching, long-lived workers and actual job serialization. Run Composer validation and audit, PHPStan level 9, unit and integration tests. Add randomized address and ordering tests. Keep live Cloudflare tests opt-in and isolated from normal pull requests.

**Release by capability.** Ship direct improvements first. Enable managed single-target profiles after their own storage, provider and operational gates. Qualify combined, multi-host and regional failover profiles independently. Mark untested combinations experimental. Make breaking changes to existing method contracts or defaults only in a major release.

## 7. Migrate and roll back

1. **Inventory and snapshot.** Identify each list owner, zone rule, file, active Nginx master and existing writer. Export both providers. Replace legacy wildcard includes such as `/etc/nginx/blacklist/*` with exact paths before introducing adjacent lock files. Test and verify current behaviour.
2. **Import explicitly.** Compare canonical entries from each source. For mismatches, show additions and removals for each proposed baseline. Have the owner select a source or approve a merged set. Avoid automatic union, intersection or empty initialization. Reject mixed-purpose resources.
3. **Run read only.** Populate managed state and calculate diffs without applying them. Confirm supported prefixes, protected ranges, credentials, capacity, reload permissions and rollback artifacts. Repeat until unexplained differences are gone.
4. **Cut over one policy.** Pause direct writers, drain pending work, repeat the final comparison and transfer ownership. Start with an isolated origin and test zone on a dedicated list. Expand to production policies in stages. A shared Cloudflare list affects every referencing zone.
5. **Roll back safely.** Pause dispatch, resolve in-flight operations and preserve accepted changes. Restore an approved snapshot as a new revision, verify every target and replay any still-required later decisions. Return ownership to the previous writer only after reconciliation. Retain the journal for investigation.
