# Phase 4 IP filtering experiment

**Decision.** Keep njs for dynamic IP filtering in the lab. Keep the 4,096-entry default. Use native Nginx `geo` with batched reloads for large, slowly changing lists. We did not qualify a higher production limit. For deployments that need both high sustained throughput and frequent updates, the measured CPU cost warrants a small native-module feasibility study. Resolve persistence separately before adopting either dynamic approach.

## Before and after at 4,096 entries

The original engine rebuilt the entire list for one IP change. The new implementation touches the changed keys and their positions in the expiry index. During an edit the other worker can still read the previous decisions. Large replacements use a separate staging area.

| Measurement | Original | Incremental |
| --- | ---: | ---: |
| Median write acknowledgement | 37.76 ms | 0.78 ms |
| Median time to observe the decision on both workers | 39.01 ms | 1.37 ms |
| Allowed request p99 while changing entries | 28.20 ms | 2.23 ms |
| Mixed request p99 while changing entries | 29.84 ms | 13.86 ms |
| Full initial snapshot | 67.69 ms | 86.99 ms |
| Active dictionary pages in use | 0.60 MiB | 1.31 MiB |

The first four rows use medians of three run-level statistics at 1,000 scheduled requests per second with 32 client handles and ten edits per second. Acknowledgement and activation use the allowed-traffic case. The small activation samples are useful for comparison only. The last two rows are single observations. Incremental updates made frequent edits much cheaper at the expense of memory and initial publication time.

## Capacity experiments

The table shows initial load time, median single-change acknowledgement during allowed requests, the worst observed time to verify a change across both workers, and active dictionary pages used. The worst case spans both allowed and mixed traffic at 1,000 scheduled requests per second and ten changes per second. We continued exploratory sizing after missing performance goals. The larger tiers have no production qualification.

| Entries | State files | Load | Median ACK | Worst activation | Active slot |
| ---: | --- | ---: | ---: | ---: | ---: |
| 4,096 | Enabled | 0.09 s | 0.78 ms | 41.03 ms | 1.3 MiB |
| 10,000 | Enabled | 0.27 s | 0.86 ms | 4.76 ms | 3.1 MiB |
| 50,000 | Enabled | 1.11 s | 0.77 ms | 2.21 ms | 15.6 MiB |
| 100,000 | Enabled | 4.05 s | 0.82 ms | 94.45 ms | 31.2 MiB |
| 500,000 | Enabled | 26.62 s | 0.93 ms | 1,503.69 ms | 156.1 MiB |
| 1,000,000 | Enabled | Loaded | Trial stopped | Timed out | — |
| 500,000 | Disabled | 13.52 s | 0.87 ms | 7.10 ms | 156.1 MiB |
| 1,000,000 | Disabled | 28.74 s | 0.82 ms | 2.26 ms | 312.1 MiB |

The [million-entry memory-only run](benchmarks/memory-1000000.json) recorded 226 MiB peak PHP allocation. Nginx proportional memory, including the native geo comparison data, rose from approximately 180 MiB to 506 MiB. The entries and index in the active slot consumed about 327 bytes per entry for this fixture. Budget for both slots during replacement. Recycling the old slot took another 8.14 seconds. Peak deployment memory may be higher.

**What failed.** At 500,000 entries with persistence, two mixed runs needed over one second to confirm a change on both workers. At one million, the list loaded, rejected entry 1,000,001 and served requests. A subsequent single-address update [timed out at 3,001 ms](benchmarks/incremental-1000000-failure.txt). We stopped that trial. A timeout leaves the operation outcome unknown.

**Why compare memory-only runs.** Njs 1.0.3 schedules a save for a changed persistent dictionary. Its [save routine](https://github.com/nginx/njs/blob/1.0.3/nginx/ngx_js_shared_dict.c#L2641-L2740) renders the dictionary as JSON before writing the file. A one-key update can still trigger work proportional to the whole dictionary. Disabling state files only in disposable instances isolates that cost. A memory-only process loses the list when it restarts. It needs a separate authoritative store and verified restore before deployment.

### Throughput and readiness

One PHP load generator produced similar throughput across the three routes despite much higher worker CPU time under njs. The [four-generator comparison](benchmarks/parallel-4096.json) used 32 concurrent handles, a static 4,096-entry list, allowed requests and rotating route order across three two-second rounds.

| Route | Median requests per second | Range |
| --- | ---: | ---: |
| Plain Nginx | 50,610 | 43,873–63,791 |
| Native geo | 57,594 | 56,421–63,342 |
| njs | 28,778 | 26,070–29,938 |

Njs handled about 43% fewer requests per second than plain Nginx by median. Its highest run was below the lowest run of either native route. Host variability and short trials make the exact percentage uncertain. The results do not imply that adding geo makes Nginx faster. They also exclude the cost of republishing a native include and reloading Nginx.

**Architecture choice.** For the next experiment, repeat the throughput comparison on dedicated hardware with a representative upstream and update rate. If the gap persists and the 5% objective remains essential, compare a minimal native lookup with the same fixtures before committing to a C module. For dynamic lists, compare a separate durable publisher feeding memory-only dictionaries with the built-in state files. The memory-only lab cannot be promoted directly.

**Release gates.** The original targets included less than 5% throughput loss, less than 1 ms of additional p99 latency and sub-second local activation. We did not meet them consistently. No incorrect responses were observed in the completed runs. Scheduled requests that could not be sent count separately. For example, at 500,000 persistent entries, 190 of 6,000 scheduled requests in the two update cases were never sent. A capacity test that accepts the keys is insufficient evidence of service quality.

## Reproduce

Use the [lab setup](njs.md) on Linux with PHP CLI, cURL, Composer development dependencies, IPv4 and IPv6 loopback, and readable `/proc` accounting. Each command starts a private two-worker instance. The interactive demo and system service are independent.

```sh
vendor/bin/phpunit examples/njs/LiveTest.php
php examples/njs/bench.php
php examples/njs/scale.php --size=4096 --restart > local.json
php examples/njs/scale/summary.php local.json
php examples/njs/scale.php --size=10000 --quick --seconds=1 --restart
php examples/njs/scale.php --size=500000 --quick --seconds=1 --volatile
php examples/njs/scale.php --size=4096 --parallel
php examples/njs/scale/summary.php
```

Only run the large tiers on a machine with enough free memory and temporary disk space. Each slot reserves 2 MiB plus 512 bytes per configured entry, rounded up to a whole MiB. At one million the two slots alone reserve 982 MiB. Native `geo`, worker memory, PHP arrays, the upload and state serialization are additional costs. The benchmark holds the fixture in memory and writes a matching native `geo` include in its temporary directory.

### Method and limits

- Test host used an Intel i7-1165G7 with eight logical CPUs, Ubuntu 24.04 amd64, PHP 8.4.28, Nginx 1.30.9 and njs 1.0.3 with QuickJS. Other activity on this host caused appreciable variability. Plain Nginx, `geo` and njs share the same two workers, so persistence pauses can also delay the plain route.
- [Raw reports](benchmarks/) contain the engine checksum, counts, timings and Linux memory samples. The [original run](benchmarks/baseline-4096.json) used the unchanged MVP before the write-path change. The [current harness](../examples/njs/scale.php) runs against the current checkout. Case names encode route, traffic mix, number of client handles, offered requests per second and changes per second. A zero request rate means unpaced.
- The full comparison used three runs of two seconds per case. Higher tiers used three one-second runs of the smaller `--quick` matrix. The short samples are exploratory. The lab checked a seeded set of 69 IPv4 boundary and overlap decisions against Symfony IpUtils. The live tests separately cover IPv6, TTL renewal, partial snapshots, stale revisions and capacity rejection.
- The capacity fixture is approximately three quarters IPv4 hosts and one quarter IPv6 hosts with two additional CIDR prefixes. The miss client connects from `127.0.0.1` and the hit client from `::1`. A separate writer removes, re-adds with a TTL and renews `127.0.0.3`. Two persistent connections pinned by worker PID check activation. Stable traffic is independent of this changing address.
- Paced latency includes time waiting for the load generator to issue a scheduled request. Unpaced results are client-observed throughput. The script also records Nginx CPU ticks, sampled proportional and private memory, PHP peak allocation, startup, a 1,000-entry expiry batch and inactive-slot cleanup. The cold start includes native `geo` configuration. Restart checks through 100,000 entries cover graceful termination only.
- The lab does not establish sustained peak throughput, crash safety, multi-host ordering, production network latency or the cost of every possible CIDR distribution. Cloudflare and the file installer were outside this njs performance experiment.
