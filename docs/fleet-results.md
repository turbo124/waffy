# IP filtering release candidate evidence

Local runs on 30 December 2026 in Sydney. The [deployment guide](fleet.md) describes the architecture, operating procedures and release gates. The current recommendation is isolated staging. Production qualification remains open.

The lab used the modified Lua fork, Nginx 1.24.0 with two workers, CrowdSec 1.8.3, loopback traffic and disposable SQLite databases. The host was shared with other workloads. The final build of `1.0.0-rc.1` produced SHA-256 `5589b3db0a951b4f908ac39b022da16cede82c6ee8ded1e59a6b9aced67438f9` twice locally. These development runs include tests performed while the candidate was being assembled. Use the full runner on a fixed release before promotion.

| Check | Observed outcome |
| --- | --- |
| PHP integration and unit tests | 48 tests, 168 assertions. PHPStan level 9 and Composer validation passed. |
| Bouncer suite | 32 Test::Nginx files, 117 tests. Includes an undersized dictionary and simulated capacity errors. |
| [Laravel and LAPI](benchmarks/crowdsec/fleet/laravel.json) | Cold 503, IPv4, IPv6, CIDRs, expiry, allowlist, removal, another owner and API recovery passed. |
| [Three origins](benchmarks/crowdsec/fleet/origins.jsonl) | Shadow, promotion, outage, stale 503, two superseding changes, catch-up, drift repair, expiry and clear. All three verified revision 6. |
| [Bulk delivery](benchmarks/crowdsec/fleet/scale.jsonl) | One origin verified 100,000 entries in 72.64 seconds. Filtered clear verified in 13.48 seconds. Peak PHP allocation reported by the process was 114.1 MiB. |
| [Capacity and recovery](benchmarks/crowdsec/fleet/recovery.json) | Cold ready in 5.04 seconds. Two rejected updates left all 100,000 active keys intact. Worker replacement and full publication took 4.36 seconds. A filter change removed all keys, and restoring the filter restored 100,000. |
| [Deployment](benchmarks/crowdsec/fleet/deployment.jsonl) | Reproducible packaging, checksum rejection, activation, rollback and failed initialization recovery passed with disposable release versions and a real Nginx master. |
| [Short soak](benchmarks/crowdsec/fleet/soak-smoke.jsonl) | 60 seconds, 60,000 requests, no missed sends or incorrect statuses. LAPI-to-HTTP propagation p99 was 1.008 seconds. Request p99 was 4.122 ms. Reload took 5.02 seconds. Largest sampled combined Nginx and LAPI PSS was 324.4 MiB. |
| [Short saturation comparison](benchmarks/crowdsec/fleet/performance-smoke.jsonl) | 492,176 measured requests across both paths, zero incorrect responses. Failed the 5% throughput variation and 1 ms added p99 gates. |
| Cloudflare | Mocked API, pagination, ownership, pending operation recovery, HTTP 429, interrupted writes, expiry, conflict detection and live-test preflight passed. Live Lists API and staging WAF enforcement remain unverified. |

An [earlier recovery run](benchmarks/crowdsec/fleet/before-takeover-adjustment.json) took 10.35 seconds to replace the writer. Warm takeovers now request their first snapshot after 100 ms. Cold starts retain the original polling interval. Host load varied, so the change alone cannot explain the entire difference.

The smoke comparison used two one-second measurements after one second of warm-up per route. It exercised 0 and 1,000 entries. With 1,000 entries, blocked throughput had 47.4% sample variation on the protected path and 8.0% on the plain path. Paired added p99 latency ranged from −0.002 to 6.000 ms for that workload. These brief samples cannot establish a throughput trend by list size. The short soak sampled memory during a reload and an outage. It cannot establish 24-hour stability or a peak memory budget.

Before production, run the seven-round performance matrix and 24-hour soak on a dedicated host, run the isolated live test list, and confirm a controlled allow and block through the real proxy chain and staging WAF rule. Keep the canary drained on any failed acceptance check.
