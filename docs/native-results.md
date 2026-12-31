# Native IP filter measurements

**Decision.** Continue native development for origins with frequent updates and high throughput. In the million-entry experiment, native throughput was 2.2% below the unfiltered median and about 2.38 times njs throughput. All four million-entry rounds met the provisional 5% loss target. One of four 4,096-entry rounds missed it. These short runs support an MVP and leave production qualification open.

## Four-way throughput

Each row shows the median of four three-second samples in requests per second. Four PHP processes issued allowed requests over 32 concurrent local connections. Route order rotated each round. The harness verified expected decisions on both IPv4 and IPv6 before timing each comparison. No request errors were recorded.

| Entries and raw data | Plain | Nginx geo | Waffy njs | Waffy native | Native vs plain |
| ---: | ---: | ---: | ---: | ---: | ---: |
| [4,096](benchmarks/native-parallel-4096.json) | 50,545 | 55,611 | 25,004 | 56,373 | +11.5% |
| [1,000,000](benchmarks/native-parallel-1000000.json) | 67,841 | 65,751 | 27,906 | 66,349 | −2.2% |

All four routes shared two Nginx workers and served the same cached eight-byte file. Plain means filtering disabled on that route. Both modules were loaded in the process. The JavaScript dictionaries were volatile, matching the native module's in-memory lifetime. The static geo list loaded at configuration time. A geo reload was outside the timed window.

At 4,096 entries the paired native changes were +26.9%, −16.1%, +4.4% and +0.5%. The spread makes it unsafe to infer that adding a filter makes the server faster. At one million, changes were +2.1%, −1.0%, −0.3% and −3.8%. The client, server and other host activity competed for the same CPUs. Compare implementations within a single experiment. The earlier [njs experiment](njs-scale-results.md) used a different response path.

## Capacity and activation

Each profile loaded a full snapshot, rejected one additional host with HTTP 507 and verified the unchanged revision. The lab ran 69 IPv4 boundary checks against Symfony IpUtils per profile. Separate live tests covered IPv6, both /0 routes, overlapping blocks, expiry, stale uploads, full replacements during traffic, graceful reload and cold start.

| Entries and raw data | Initial publication | Allocated zone space | Configured zone | PHP peak | Edit ACK | Both workers | Slowest activation |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| [4,096](benchmarks/native-4096.json) | 15.06 ms | 0.41 MiB | 2 MiB | 6 MiB | 0.44 ms | 0.79 ms | 3.37 ms |
| [100,000](benchmarks/native-100000.json) | 337.59 ms | 9.48 MiB | 12 MiB | 29 MiB | 0.48 ms | 0.84 ms | 4.66 ms |
| [1,000,000](benchmarks/native-1000000.json) | 4,168.79 ms | 92.57 MiB | 108 MiB | 226 MiB | 0.46 ms | 0.80 ms | 4.02 ms |

Initial publication is one observation including client normalization, chunked upload and activation. Zone allocation subtracts free pages from configured bytes and covers both tables. This differs from resident memory. Linux process samples in the raw reports also include the geo comparison structure. PHP peak includes the fixture and serialization.

The writer removed, re-added with a TTL and renewed a separate host ten times per second. Immediately following each acknowledgement, two persistent connections pinned to different worker PIDs checked the decision. ACK and both-worker times are medians of three run-level medians during allowed traffic at 1,000 scheduled requests per second. The slowest activation includes mixed traffic. All 360 edits across three profiles completed with zero busy responses or observed incorrect decisions. There were no request errors or unsent paced requests in these runs.

## Tail latency under updates

Median of the three run-level p99 latencies, in milliseconds, at 1,000 scheduled requests per second. Paced latency includes load-generator delay. Each sample lasted two seconds with 32 client connections. The plain route had no writes.

| Entries | Plain allowed | Native allowed with edits | Native mixed with edits |
| ---: | ---: | ---: | ---: |
| 4,096 | 0.402 | 1.311 | 1.264 |
| 100,000 | 4.579 | 0.412 | 0.761 |
| 1,000,000 | 0.449 | 0.463 | 2.898 |

All three allowed-traffic medians were within the proposed 1 ms of additional p99 latency. Individual samples varied substantially. At 4,096 entries a native allowed run reached 5.48 ms. At 100,000 the plain route reached 26.00 ms. At one million mixed traffic exceeded plain allowed latency by 2.45 ms. Mixed traffic includes 403 responses and IPv6 requests, so a matched control is still needed. The short run lengths and small activation samples do not establish a production latency guarantee.

## Reproduction and limits

Run the [lab setup](native.md) first. Use a PHP CLI memory limit sufficient for a million addresses. Run one benchmark at a time.

```sh
for size in 4096 100000 1000000; do
    php examples/njs/scale.php --native --size="$size" --quick --runs=3 --seconds=2
done
for size in 4096 1000000; do
    php examples/njs/scale.php --native --size="$size" --parallel --runs=4 --seconds=3
done
php examples/njs/scale/summary.php docs/benchmarks/native-*.json
```

- The test host ran Ubuntu 24.04 amd64, Intel i7-1165G7 with eight logical CPUs, PHP 8.4.28, Nginx 1.30.9 and njs 1.0.3 with QuickJS. Laravel integration used 13.49.0.
- The fixture contains predominantly exact hosts, approximately three quarters IPv4 and one quarter IPv6, plus two CIDRs. Stable misses originate from `127.0.0.1` and hits from `::1`. The writer changes `127.0.0.3`. The million-entry trial does not predict performance with every possible prefix length or a uniformly random working set.
- The raw reports identify the module binary by SHA-256. The larger four-way comparison followed the addition of a configuration guard against resizing a live zone. The lookup and update code was identical across runs.
- The quick matrix uses one generator. Only the four-way comparison uses four generators. The two throughput figures measure different client limits. The raw data includes CPU ticks, latency distributions, memory samples, 1,000-entry batch timing and recycling time.
- The next tests should cover a dedicated traffic source, broader CIDR distributions, higher worker counts, longer concurrent replacements, contention, expiry bursts, crash recovery and a sustained soak. These measurements used the direct driver. [Managed recovery](native-recovery.md) now restores the native zone from SQLite after restart. The [recovery and release plan](ip-filtering-roadmap.md) remains open.
