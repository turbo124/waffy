# Nginx and CrowdSec IP filtering measurements

These historical results use the official bouncer. See the [modified bouncer results](crowdsec-capped-results.md) for the current 100,000-entry limit and recovery checks.

**Recommendation.** Keep CrowdSec experimental for temporary bans on hosts already using its decision ecosystem. Retain managed native as Waffy's lead candidate for a large IP policy with tight activation and recovery targets. The official Lua bouncer missed the [provisional 5% throughput loss target](ip-filtering-roadmap.md) by a wide margin in this loopback workload. The [previous native measurements](native-results.md) used a different Nginx build and different sample lengths. Compare each backend with its own control.

## Allowed IPv4 throughput

Three rotating two-second rounds per route, in median requests per second. The same Nginx instance served a cached eight-byte file on all routes. Plain bypassed the bouncer, `geo` used an equivalent static list, and the protected route called the unmodified bouncer. Four independent PHP load generators maintained eight connections each. The machine also ran the server, so these are short comparative samples.

| Decisions and raw results | Workers | Plain | Nginx geo | CrowdSec | Loss vs plain |
| ---: | ---: | ---: | ---: | ---: | ---: |
| [4,096](benchmarks/crowdsec/4096-2.json) | 2 | 66,370 | 64,607 | 16,180 | 75.6% |
| [4,096](benchmarks/crowdsec/4096-8.json) | 8 | 53,257 | 66,645 | 27,019 | 49.3% |
| [4,096](benchmarks/crowdsec/4096-16.json) | 16 | 66,308 | 66,573 | 27,568 | 58.4% |
| [100,000](benchmarks/crowdsec/100000-2.json) | 2 | 66,358 | 65,236 | 17,180 | 74.1% |
| [1,000,000, incremental](benchmarks/crowdsec/1000000-2-incremental.json) | 2 | 67,688 | 63,226 | 16,322 | 75.9% |

At 4,096 entries, moving from two to eight workers raised bouncer throughput by 67%. Doubling again to 16 added about 2%. The eight-worker plain results ranged from 52,088 to 65,015 requests/s, so the percentage losses depend on a noisy control. We tested larger lists with two workers only.

## Loading and recovery

| Initial decisions | Workers | Seed via Waffy | First ready | Restart to ready | Nginx PSS | LAPI PSS |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4,096 | 2 | 1.24 s | 1.22 s | 1.50 s | 17.2 MiB | 92.1 MiB |
| 4,096 | 8 | 1.22 s | 1.22 s | 1.47 s | 23.7 MiB | 93.1 MiB |
| 4,096 | 16 | 1.15 s | 1.22 s | 1.51 s | 32.2 MiB | 96.4 MiB |
| 100,000 | 2 | 24.33 s | 20.02 s | 16.61 s | 350.4 MiB | 123.2 MiB |
| 1,000,000, incremental | 2 | 296.96 s | — | — | 459.7 MiB | 113.9 MiB |

The [one-million-entry cold run](benchmarks/crowdsec/1000000-2.json) took 235.63 seconds to populate LAPI and **failed the eight-minute startup limit**. Three diagnostic reads while startup was pending returned 293,744 cached decisions at about 215 seconds, 326,832 at 282 seconds, and 411,328 at 468 seconds. No traffic or restart result is claimed for this cold run. The last two counts were sampled while an independent incremental import was running on the same host. This cutoff is a lab limit. It does not establish a hard ceiling for CrowdSec.

In a separate **incremental run** we started Nginx with an empty LAPI, waited for the first poll, then submitted the same million addresses in batches while the bouncer was running. This let us test a fully populated cache. The seed time here includes starting Nginx and waiting for the last batch. Loading overlapped with part of the cold experiment. Timed HTTP traffic started after the cold experiment stopped. We verified 1,000,000 cached decision keys before measuring throughput, then 1,003,333 after the paced tests. This path has no safe recovery guarantee. An empty initial poll can mark the bouncer ready long before the desired policy is loaded.

Each time is one observation. Seeding includes generating the geo include and writing up to 1,000 decisions per alert through the PHP client. First ready includes Nginx parsing the geo file, its first poll, the bouncer's startup marker and checks for a blocked IPv6 address and an allowed IPv4 address. The lab counts the cached decision keys after that timer stops. Restart includes starting LAPI on the existing database and starting a fresh Nginx master after adding 3,333 more decisions. PSS is proportional resident memory after the first cache check, including the geo list, Lua runtime and shared dictionary. It is a point sample. The data cannot establish a maximum supported list size.

The [Laravel integration run](benchmarks/crowdsec/check.json) observed HTTP 503 on the guarded route before initial sync. The regular route in the scale tests initially returned 200 for an IPv6 address already banned in SQLite. Once synchronized, both workers enforced the expected bans. The one-second polling interval gave roughly 0.98 s from acknowledgement to observed CIDR enforcement and removal in the integration run. A five-second ban disappeared after about four seconds. Treat expiry as approximate. During a two-second LAPI outage cached bans continued to apply, writes failed, and after recovery the bouncer picked up a new ban. Clearing Waffy's decisions preserved a separately owned ban.

## Traffic during writes

The paced test offered 1,000 HTTP requests per second across 32 connections for three seconds per profile. Requests alternated allowed IPv4 and denied IPv6, with expected statuses 200 and 403. Latency includes scheduling delay. Each nonzero column submitted one batch per second. The new addresses were separate from the fixed traffic probes. The first batch includes machine authentication. After the final batch, the harness checked its last IP over HTTP and counted all cached decisions.

| Initial decisions | Workers | No writes | 1 IP/s | 10 IPs/s | 100 IPs/s | 1,000 IPs/s |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4,096 | 2 | 520 µs | 489 µs | 519 µs | 560 µs | 998 µs |
| 4,096 | 8 | 544 µs | 1,126 µs | 503 µs | 3,190 µs | 2,661 µs |
| 4,096 | 16 | 559 µs | 504 µs | 507 µs | 545 µs | 509 µs |
| 100,000 | 2 | 553 µs | 5,218 µs | 501 µs | 603 µs | 524 µs |
| 1,000,000, incremental | 2 | 593 µs | 493 µs | 514 µs | 548 µs | 3,977 µs |

Each cell is one p99, rounded to microseconds. The 100,000-entry results show substantial variation between short samples. They do not establish a latency guarantee. With a million decisions in cache, the 1,000-IP batches took 386, 278 and 227 ms for LAPI to acknowledge. After the last acknowledgement, the final IP took another 1.14 s to return HTTP 403. The slowest mixed request in that sample took 28.49 ms.

## Individual writes

The [standalone writer test](benchmarks/crowdsec/writes.json) started with 4,096 decisions and two workers. One authenticated PHP client issued serial, single-address additions with an allowlist preflight per call. Each three-second window ran alongside 1,000 mixed HTTP requests/s on the guarded route. Once the last IP was blocked, the lab checked each submitted IP over HTTP. All submitted addresses passed. The read probes had zero errors or unsent requests.

| Offered writes/s | Observed writes/s | Submitted / scheduled | Median API acknowledgement | Wait after last acknowledgement for last IP |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 1 | 3 / 3 | 4.37 ms | 586 ms |
| 10 | 10 | 30 / 30 | 4.48 ms | 597 ms |
| 100 | 100 | 300 / 300 | 4.03 ms | 870 ms |
| 1,000 | 281.2 | 845 / 3,000 | 3.30 ms | 849 ms |

At the highest rate the writer ran out of time to submit 2,155 operations. Batch the input when possible and apply backpressure to the queue. The 100 writes/s test saw mixed-traffic p99 reach 7.57 ms. This short test cannot establish a sustained rate or a cluster limit. A [second run during a separate import](benchmarks/crowdsec/writes_concurrent.json) reached 250.7 individual additions/s.

**Clear is observable in stages.** Once LAPI acknowledged clearing 5,274 decisions, the first test IP took 655 ms to return 200. There were still 2,621 cached bans at that point. The cache was empty after 684 ms. Applications that require atomic replacement should use a backend with explicit snapshot activation.

## Reproduction

Follow the [lab setup](crowdsec.md). The tested host ran Ubuntu 24.04 amd64, Linux 6.8, an Intel Core i7-1165G7 with eight logical CPUs, 32 GB RAM and PHP 8.4.28. The lab used Ubuntu Nginx 1.24.0, HTTP Lua 0.10.26, CrowdSec 1.8.3, the official Nginx bouncer 1.2.6, SQLite WAL, two Go scheduler threads, a 1,600 MiB Go memory target and a 512 MiB Lua shared dictionary. The bouncer polled every second. Its optional mTLS and CAPTCHA initialization messages are expected in this HTTP-only ban lab. The fixture consists of IPv4 and IPv6 hosts and two CIDRs, matching the earlier Waffy scale generator. The comparison excludes TLS, a real application, upstream traffic, distributed replication, AppSec and detection costs.

```sh
mkdir -p /tmp/waffy-results
php examples/crowdsec/check.php > /tmp/waffy-results/check.json
for pair in 4096-2 100000-2 4096-8 4096-16; do
    php examples/crowdsec/bench.php "${pair%-*}" "${pair#*-}" > "/tmp/waffy-results/$pair.json" || break
done
php examples/crowdsec/writes.php > /tmp/waffy-results/writes.json
php examples/crowdsec/bench.php 1000000 2 --incremental > /tmp/waffy-results/1000000-2-incremental.json
php examples/crowdsec/bench.php 1000000 2 > /tmp/waffy-results/1000000-2.json
php examples/crowdsec/summary.php /tmp/waffy-results/*-*.json
```

Run profiles individually for isolated measurements. A failed profile produces a JSON failure record and a nonzero exit status. The summary prints successful profiles and returns a failing status if any input failed.
