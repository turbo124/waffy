# Stock CrowdSec at 10,000 blocked IPs

**The list fits easily** and all decisions were correct after initial synchronization. I would trial this configuration at around 1,000 requests per second on a similar two-worker origin with an appropriate latency budget. I would keep the customized bouncer for deployments requiring fleet read-back, protected cold starts or a strict 1 ms added p99 latency target.

## Results

The [main run](benchmarks/crowdsec/stock-10000/measurements.jsonl) checked all 10,000 bans and 10,000 allowed addresses against each stock profile before timing traffic. The tuned profile handled 1,024,894 measured requests across both completed runs with zero incorrect statuses and zero missed sends. This count excludes plain Nginx, the previous profile, warm-up and the interrupted first attempt. The tuned profile loaded in 1.64 seconds after Nginx launch, with LAPI already seeded. The stock route returned HTTP 200 for a banned address before that first load. Keep the origin drained until a real known-banned probe gets HTTP 403 and a known-allowed probe gets HTTP 200. Repeat on every cold start.

The tuned profile had 48.17 MiB of free shared pages in its 50 MiB dictionary. Nginx proportional memory after the initial checks was 22.3 MiB, compared with 24.1 MiB for the older lab profile. A smaller shared-memory reservation does not translate directly into resident-memory savings.

### Saturation

Median requests per second with 32 clients. The plain and tuned columns each cover seven alternating rounds. The range and coefficient of variation apply to the tuned column only.

| Client traffic | Plain Nginx | Tuned stock | Tuned range | Variation |
| --- | ---: | ---: | ---: | ---: |
| Allowed | 28,462 | 5,060 | 3,684–6,310 | 17.0% |
| Blocked | 29,755 | 22,644 | 8,686–30,316 | 33.1% |
| Half allowed, half blocked | 29,029 | 9,459 | 7,993–10,216 | 9.2% |

The first three rounds also tested the previous configuration. For those same three rounds the previous and tuned medians were 5,125 and 4,812 allowed requests/s, 21,003 and 18,740 blocked requests/s, and 9,025 and 9,459 mixed requests/s. The smaller 403 body reduces response bytes. These samples do not establish a throughput improvement. Even the controls varied by 9.6–18.7%. No tuned workload met the 5% variation goal.

### Fixed-rate traffic

Each row uses one pair of sequential ten-second measurements. These p99 values include queueing and generator scheduling. The [client mix run](benchmarks/crowdsec/stock-10000/clients.jsonl) changes the hit rate while keeping the 10,000-host policy.

| Blocked share | Offered requests/s | Plain p99 | Tuned p99 | Tuned missed sends |
| --- | ---: | ---: | ---: | ---: |
| ~50% | 1,000 | 4.89 ms | 10.53 ms | 0 |
| ~50% | 2,500 | 4.95 ms | 11.54 ms | 0 |
| ~50% | 5,000 | 37.62 ms | 14.77 ms | 0 |
| ~1% | 1,000 | 2.72 ms | 2.61 ms | 0 |
| ~1% | 2,500 | 1.81 ms | 4.68 ms | 0 |

The [initial attempt](benchmarks/crowdsec/stock-10000/initial.jsonl) returned all 50,000 responses correctly at 5,000 requests/s, with the p99 reaching the generator's 100 ms histogram limit. Its maximum was 253 ms. The rerun retained the longer tail and measured 14.77 ms p99 for the same offer. Host noise affected the plain control too. The faster filtered time in one pair is insufficient evidence that filtering increases speed. I would avoid sizing an origin for 5,000 sustained requests/s on these figures.

### Why traffic mix matters

In the pinned v1.2.6 source, `csmod.allowIp` iterates the prefix masks in `plugins/crowdsec/iputils.lua`. Exact host matches can return early. An allowed request searches all 33 IPv4 or 129 IPv6 masks even when the list contains only hosts. With the same policy, three additional rounds of allowed traffic produced a median 10,824 requests/s for IPv4 alone and 2,550 requests/s for IPv6 alone. This helps explain why the rate of allowed IPv6 requests matters when selecting a capacity target.

### Changes under load

At 1,000 mixed requests/s, a 22-second run alternated eight removals and eight additions of a single canary. The active count varied between 9,999 and 10,000. Median time from PHP submission to the first expected HTTP status was 918 ms, with a maximum of 1,001 ms. This includes authentication, API acknowledgement and the next poll. All 22,000 timed responses were correct, with 3.26 ms request p99 and no missed sends. The final cache checks counted 10,000 entries in each profile.

## Which bouncer and parameters

This uses the original CrowdSec Nginx bouncer v1.2.6. The upstream Lua source and templates were byte-checked against the pinned archive. The custom fork was disabled. The target was exactly 10,000 individual hosts, including 7,500 IPv4 and 2,500 IPv6 addresses. No networks were included. This is a test population. The official bouncer does not acquire a hard 10,000-entry limit from these settings.

Both profiles use stream mode, bans only and a one-second poll. The previous profile is the existing Waffy scale lab with stock Lua. The package's shipped configuration example uses live mode, which was outside the test.

| Parameter | Previous stock lab | Tuned stock lab |
| --- | ---: | ---: |
| Nginx `crowdsec_cache` size | 512 MiB | 50 MiB |
| `STREAM_REQUEST_TIMEOUT` | 60,000 ms | 15,000 ms |
| HTTP 403 body | 13,868 bytes | 162 bytes |
| Workers | 2 | 2 |

Use the [local override](../examples/crowdsec/stock-10000/crowdsec-nginx-bouncer.conf.local) with the stock IP-only bouncer. Keep the existing LAPI URL and unique key. In the Nginx HTTP configuration, the tested stock declaration is `lua_shared_dict crowdsec_cache 50m;`. The upstream 1.2.6 configuration already uses that size. Keep just one declaration. The Lua `CACHE_SIZE` parameter is unused. The clear template path asks Nginx to return its standard 403 and produces an expected message about an empty template at initialization.

The stock bouncer has no Waffy read-back endpoint, shadow mode or double-buffered publication. This profile works with the direct CrowdSec writer. The [fleet controller](fleet.md) needs the customized bouncer for origin verification.

## Reproduction

Use the unprivileged [lab setup](crowdsec.md), Linux taskset, four physical cores and Go 1.22 or later. From the Waffy repository root run each profile sequentially on an idle host.

```sh
unset WAFFY_CROWDSEC_LUA_LIB
php examples/crowdsec/stock-10000.php > measurements.jsonl
php examples/crowdsec/stock-10000.php --clients > clients.jsonl
```

Add `--full` to the first command to extend the saturation trials from 1 second of warm-up and 3 seconds of measurement to 10 and 30 seconds respectively. The fixed-rate trials take 10 seconds each after a 1-second warm-up. The separate change trial runs for 22 seconds and excludes the changing address from the random traffic pool. All other traffic measurements use the full list.

Nginx 1.24.0, HTTP Lua 0.10.26, CrowdSec 1.8.3 with SQLite WAL and the loopback load generator ran on one shared Intel Core i7-1165G7 system. Two Nginx workers shared CPUs 0 and 1. The Go generator used CPUs 2 and 3 with 32 concurrent clients. CPU affinity does not reserve physical cores. The two stock profiles had independent LAPIs. The plain routes returned the same status mix as the protected routes with a standard Nginx 403. Only one generator ran at a time.

Randomized addresses go through the stock `Allow` handler on a disposable loopback-only route. The lab also checks actual IPv4 and IPv6 loopback sources. Keep the synthetic address header out of deployments. Measurements exclude per-denial logging, access logs, TLS, PHP application time and upstream proxying. Fixed-rate latencies include scheduling delays from the intended send time to completion. Saturation trials send another request after each completion, so they measure a different workload. The raw `Rate` in fixed-rate records counts requests per scheduled second, including any late completions. Look at latency and missed sends before interpreting it as sustainable capacity.
