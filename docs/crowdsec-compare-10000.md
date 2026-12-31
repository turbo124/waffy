# CrowdSec on Nginx with 10,000 banned IPs

**I would take the customized bouncer into a staging canary for Waffy.** With mostly legitimate traffic it used much less CPU, especially for IPv6 clients. It also withheld access until its first policy was loaded. Stock is a reasonable option for a smaller origin around 1,000 requests/s on similar hardware if its latency fits the application and the load balancer keeps the origin drained until a known ban returns 403 and a known allowed client gets 200. For a workload dominated by blocked requests, the throughput difference alone gives little reason to maintain a fork.

The main run compared CrowdSec Nginx bouncer **v1.2.6** with the packaged Waffy bouncer **1.0.0-rc.1** using 7,500 IPv4 and 2,500 IPv6 host bans. Both returned the expected status for every ban and every one of 10,000 unlisted clients after initial sync. Across the main run and a separate follow-up, the two bouncers handled **3,981,485 timed requests** with zero incorrect responses, transport errors or missed sends. This excludes plain Nginx, warm-up traffic and the initial checks. The fork served more requests because the saturation runs last a fixed time.

## Throughput

Median completed requests per second over seven rounds with both address families. Each run had one second of warm-up and three measured seconds. The ratio divides the fork median by the stock median. CPU time is the median Nginx process CPU per measured request, estimated from process ticks.

| Client mix | Plain Nginx | Stock | Fork | Ratio | Stock CPU | Fork CPU |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| All allowed | 31,302 | 5,987 | 28,833 | 4.82× | 332 µs | 45 µs |
| Half blocked | 32,016 | 10,808 | 32,621 | 3.02× | 182 µs | 43 µs |
| All blocked | 29,549 | 29,550 | 32,119 | 1.09× | 57 µs | 43 µs |

The fork was faster in all seven paired rounds for allowed traffic and all seven for the half-blocked mix. On allowed traffic, even the fork's slowest result of 20,481 requests/s exceeded stock's fastest of 6,527. For blocked traffic the ranges overlap. A small lead over a separately timed plain run is consistent with host variation and a shared load generator approaching its limit.

### What changes for an allowed client

In the pinned stock library, `csmod.allowIp` generates a candidate key and checks the shared dictionary for every mask until it finds a match. Exact bans can return early. A miss checks all 33 IPv4 or 129 IPv6 masks. The fork's `decision_cache.lookup` checks the exact address first. With a valid prefix index and no networks in this policy, it has no shorter prefixes to try. It also checks the published version for consistency. Neither implementation scans 10,000 IPs for each request.

Three extra rounds varied the clients while keeping all 10,000 bans loaded. Each row gives the median allowed requests/s.

| Clients | Stock | Fork | Ratio |
| --- | ---: | ---: | ---: |
| IPv4 only | 14,231 | 28,297 | 1.99× |
| IPv6 only | 2,506 | 25,779 | 10.29× |

IPv6 results varied substantially. The stock throughput ranged from 1,706 to 2,709 requests/s and the fork from 18,285 to 32,789. The much larger gain on IPv6 is consistent with skipping masks. Other code changed too, including address parsing and metrics, so this test cannot isolate one optimization.

## Latency at the same offered load

These requests used approximately 99% allowed clients. The table reports the median and range of three **per-run p99 latencies** in milliseconds for each profile. Each run measured five seconds after one second of warm-up. Latency starts at the scheduled send time, so it includes generator delays and queuing.

| Offered requests/s | Plain Nginx | Stock | Fork |
| ---: | ---: | ---: | ---: |
| 1,000 | 2.20 (1.82–2.97) | 3.52 (3.32–4.93) | 2.42 (1.49–2.43) |
| 2,500 | 2.27 (1.93–2.58) | 3.02 (2.95–213.84) | 2.09 (1.76–2.23) |
| 5,000 | 1.55 (1.54–3.47) | 8.33 (5.24–8.73) | 1.77 (1.57–3.93) |

At 5,000 requests/s the two Nginx workers together consumed approximately **1.56 CPU cores on stock and 0.32 on the fork** at the median. That leaves much more CPU time available to the fork for traffic bursts. These short tests do not establish a sustained service capacity.

The third stock run at 2,500 requests/s reached 213.84 ms p99 with a 238.39 ms maximum. It completed all 12,500 requests. I kept the observation and ran a [separate repeat](benchmarks/crowdsec/compare-10000/repeat-2500.jsonl) on fresh instances with the same address file, two seconds of warm-up, ten measured seconds and rotating order. The three p99 values in milliseconds were

| Profile | Repeat 1 | Repeat 2 | Repeat 3 |
| --- | ---: | ---: | ---: |
| Plain Nginx | 2.72 | 3.44 | 1.35 |
| Stock | 5.79 | 5.30 | 3.80 |
| Fork | 4.30 | 4.28 | 1.90 |

The large spike did not recur. These samples cannot establish its cause or a consistent performance threshold at 2,500 requests/s.

## Startup and policy changes

In the main run the first real IPv6 request from an already banned address returned **HTTP 200 on stock and 503 on the fork**. After the initial sync both returned 403. Stock took 1.62 seconds from Nginx launch to readiness and the fork took 1.36 seconds with LAPI already populated. These are individual observations. Nginx proportional memory after the initial checks was 22.6 MiB for stock and 27.1 MiB for the fork. These readings exclude LAPI and do not measure peak memory.

With 1,000 mixed requests/s for 22 seconds, the Waffy client removed and re-added one IPv4 ban eight times per bouncer. We excluded that address from the random workload and probed it separately every 20 ms. The policy varied between 9,999 and 10,000 bans. Each time below measures PHP submission to the first HTTP response showing the change, including the Local API write and stream poll.

| Bouncer | Median change | Slowest ban | Slowest removal | Traffic p99 |
| --- | ---: | ---: | ---: | ---: |
| Stock | 919 ms | 1,006 ms | 1,005 ms | 5.92 ms |
| Fork | 930 ms | 1,022 ms | 1,008 ms | 3.58 ms |

Both finished with exactly 10,000 active decisions. The fork reported zero sync failures and zero rejected updates. The one-second polling cycle dominated propagation. Sixteen observations per bouncer provide little information about rare delays.

## Release assessment

The [qualification thresholds](../examples/crowdsec/qualify.php) require at most 5% throughput variation and less than 1 ms of added p99 in every pair. The short comparison missed both targets. Across seven allowed-only rounds the sample coefficients of variation were 11.1% for plain Nginx, 9.3% for stock and 14.8% for the fork. In the half-blocked saturation test the largest paired fork p99 increase over plain was 3.84 ms. Even at a fixed 5,000 requests/s one pair showed 2.39 ms extra.

I would verify the candidate on dedicated hardware with a separate load generator, the expected IPv6 share, TLS, logging and a representative upstream. Run the [longer qualification and soak tests](fleet.md) before a production rollout.

## How to reproduce the comparison

Use the [unprivileged Linux lab setup](crowdsec.md#run-the-end-to-end-check), Go 1.22 or later, GNU tar, taskset and four distinct physical cores. From the Waffy root with the packaged release in the sibling checkout, run

```sh
unset WAFFY_CROWDSEC_LUA_LIB
archive=../lua-cs-bouncer/dist/waffy-bouncer-1.0.0-rc.1.tar.gz
php examples/crowdsec/compare-10000.php "$archive" > comparison.jsonl
php examples/crowdsec/compare-10000.php "$archive" 2500 > repeat-2500.jsonl
```

The [comparison runner](../examples/crowdsec/compare-10000.php) checks the release archive digests. If necessary, [build the pinned release](fleet.md) from the matching Lua sources first. The [raw output](benchmarks/crowdsec/compare-10000/measurements.jsonl) includes both hashes, the configuration and generator hashes, and the address file hash. I also compared all installed upstream Lua files with their originals in the archive before running the test.

- Independent CrowdSec 1.8.3 Local APIs with SQLite WAL. Waffy submitted ten batches of 1,000 exact bans per instance. The [fixture](../examples/crowdsec/hosts-10000.php) verified every allowed and blocked address over HTTP before timing requests.
- Two Nginx 1.24.0 workers per instance, HTTP Lua 0.10.26, [identical stream settings](../examples/crowdsec/stock-10000/crowdsec-nginx-bouncer.conf.local), one-second polls, standard 162-byte 403 body and the same eight-byte allowed response. The 50 MiB shared dictionary budget was one zone on stock. The fork used 43 MiB for decisions, 1 MiB for control, 2 MiB for metrics and 4 MiB for CAPTCHA. This split is specific to the 10,000-host comparison.
- Shared Intel Core i7-1165G7. Nginx used CPUs 0 and 1, the [Go generator](../examples/crowdsec/traffic.go) used CPUs 2 and 3. One generator ran at a time, with 32 concurrent clients. Each round reused its random seed across profiles. Saturation runs request the next response immediately after the previous one completes. Faster runs sample more addresses.
- The plain routes on the stock instance bypassed Lua access checks and matched the response mix. The filtered routes used the bouncer's `Allow` handler with synthetic client addresses on loopback only. Separate probes used actual IPv4 and IPv6 loopback sources. Keep the synthetic header and diagnostic routes out of deployments.
- This measures HTTP filtering without TLS, proxying, application work, access logging or per-denial logging. It covers exact host bans only. Networks, other remediation types and larger policies need separate tests.
