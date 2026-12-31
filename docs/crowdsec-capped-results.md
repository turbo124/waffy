# Nginx and CrowdSec with a 100,000-entry policy limit

These tests load the modified `lua-cs-bouncer` alongside Waffy using the
[local lab setup](crowdsec.md#test-the-capped-lua-bouncer). The measurements
apply to the local working tree based on upstream commit `26314ef`.
The [original benchmark](crowdsec-results.md) used a different Lua build.

## Recovery and capacity

The [capacity test](benchmarks/crowdsec/capped/recovery.json) started with
100,000 cached decisions. LAPI acknowledged an additional IP. Nginx rejected
the incremental update and the subsequent full snapshot, retained the
previous 100,000 decisions and marked the policy pending. The guarded route
returned 503. The last published policy continued to enforce its existing
IPv4 and IPv6 decisions on the regular route. Removing the excess decision
allowed a full retry to succeed without restarting Nginx.

After a forced exit of the polling worker, its replacement published a fresh
100,000-entry version in 4.97 seconds. A graceful reload excluding the Waffy
scenario reduced the active count to zero. Restoring the filter and reloading
restored all 100,000 decisions. The [Laravel integration check](benchmarks/crowdsec/capped/check.json)
also verified expiry, exact removal, ranges, another owner's ban and recovery
after a warm API outage.

The Test::Nginx suite covers an undersized standby dictionary, a negative TTL
between valid rows, deduplication, a deletion and addition at capacity,
a delta following a replacement snapshot, missing metrics metadata and live
cache contention. The smaller capacity unit test uses a test-local limit of
three to isolate these cases. The production limit was exercised with LAPI.

## Local HTTP measurements

| Initial entries and raw data | Plain req/s | Geo req/s | Bouncer req/s | Loss vs plain | Cold ready | Restart | Nginx PSS |
|---:|---:|---:|---:|---:|---:|---:|---:|
| [10,000](benchmarks/crowdsec/capped/10000-2.json) | 38,472 | 51,149 | 19,121 | 50.3% | 1.48 s | 1.63 s | 28.5 MiB |
| [20,000](benchmarks/crowdsec/capped/20000-2.json) | 63,817 | 61,614 | 34,861 | 45.4% | 1.70 s | 1.96 s | 45.7 MiB |
| [60,000](benchmarks/crowdsec/capped/60000-2.json) | 48,311 | 40,961 | 32,108 | 33.5% | 3.65 s | 5.61 s | 122.1 MiB |
| [100,000](benchmarks/crowdsec/capped/100000-2.json) | 55,535 | 52,277 | 34,937 | 37.1% | 4.67 s | 5.05 s | 199.0 MiB |

Each row uses two Nginx workers, 32 connections, a one-second poll interval
and three rotating two-second rounds per route. Throughput is the median
for allowed IPv4 requests. All routes served the same cached eight-byte file
on loopback. The client, server and database shared the host. The plain
control varied substantially, so use these figures for local comparisons
only. Nginx PSS is a point sample that includes the comparison geo list,
both banks and Lua process memory. It does not measure peak memory.

Cold readiness starts after seeding LAPI. The first protected IPv6 request
returned 503 until the first policy was published. Each accepted profile
then verified 15,000 mixed HTTP requests, including allowed IPv4 and blocked
IPv6, with no errors or unsent requests. The five workloads offered 0, 1, 10,
100 and 1,000 writes per second. Below the cap those writes added 3,333
distinct decisions. At capacity they renewed already blocked IPv4 hosts.
Restart time includes both processes with the existing SQLite database.
The full-capacity run verified exactly 100,000 active keys after restart.

An [earlier 100,000-entry run](benchmarks/crowdsec/capped/earlier-100000-2.json)
before the final standby cleanup change measured 48,343 requests/s with a
62,448 requests/s plain control. In the final run, the three protected
samples ranged from 14,140 to 41,527 requests/s. The host was under variable
load. These short runs cannot establish a throughput difference attributable
to the cleanup change or certify a production latency target.

The following incomplete attempts are excluded from the table. The generator
missed scheduled sends. All requests it sent returned the expected status.
Each affected workload was repeated without changing the acceptance checks.

- [10,000 entries](benchmarks/crowdsec/capped/excluded-10000.json) had 2 unsent requests.
- [20,000 entries](benchmarks/crowdsec/capped/excluded-20000.json) had 1 unsent request.

## Reproduce

Set `WAFFY_CROWDSEC_LUA_LIB` as described in the [lab instructions](crowdsec.md).
Run `examples/crowdsec/recovery.php` and `examples/crowdsec/bench.php` with PHP.
To check the saved samples from the Waffy repository root, run

```sh
php examples/crowdsec/summary.php docs/benchmarks/crowdsec/capped/[0-9]*-2.json
```

The lab uses Ubuntu Nginx 1.24.0 with HTTP Lua 0.10.26, CrowdSec 1.8.3,
SQLite WAL, and separate 192 MiB decision, 1 MiB control, 2 MiB metrics and
4 MiB CAPTCHA zones. No external services receive test traffic.
