# Signed bouncer qualification

## Ubuntu 26.04 package compatibility

The [nginx.org stable rehearsal](benchmarks/crowdsec/deployment/resolute.json) used the official `1.30.9-1~resolute` amd64 binary and Ubuntu 26.04 libraries extracted on an Ubuntu 24.04 host. The signed repository indexes and APT selection matched the reviewed lock. Two clean module builds on the same toolchain were byte-identical. The installer suite passed 15 tests including module archive tampering, changed binaries and incompatible profiles. The application suite passed 48 tests with 168 assertions. PHPStan passed.

Vanilla Nginx with Ansible Core 2.20.1 and stock CrowdSec with Core 2.16.3 both passed enrollment, rejection of invalid signatures, restoration after bad configuration, repeat enrollment and real IPv4 and IPv6 enforcement. These checks used isolated systemd user units. The [clean Ubuntu installation job](../.github/workflows/nginx.yml), system-wide startup and recovery, and full release qualification still need target-environment results. No 1.24 soak or throughput result carries over to the new runtime.

## Previous Nginx 1.24 deployment rehearsal

**Local deployment validation accepted.** The controller rehearsal completed 51,250 requests with zero errors or missed sends. Testing closed with a partial soak, before the queued performance matrix started. Production promotion still requires both long tests to pass. The [runbook](bouncer-deployment.md) describes the signed installer, client probes, HAProxy controls and recovery procedure. These tests started on 30 December 2026 in Sydney.

The candidate Lua archive was `1.0.0-rc.1`, SHA-256 `5589b3db0a951b4f908ac39b022da16cede82c6ee8ded1e59a6b9aced67438f9`. The installer and controller are separate from that archive. All signing keys used here were disposable. The lab used Nginx 1.24.0, two workers per origin, CrowdSec 1.8.3 with SQLite, HAProxy 2.8.30 and Ansible Core 2.16.3 on one development host. It had no access to production traffic, account credentials or a production signing key.

### Local checks

| Test | Evidence |
| --- | --- |
| Signed installer | Twelve Python tests cover archive and signature tampering, changed files, incompatible zones, idempotence, configuration drift, interrupted switches, rollback with a dead candidate, bounded recovery, capacity and misleading health responses. |
| [Initial migration](benchmarks/crowdsec/deployment/enrollment.jsonl) | A transient systemd user service started with stock CrowdSec. An invalid signature stopped before editing the sites. A separate invalid config restored the stock files without restarting Nginx. A valid enrollment then enforced IPv4 and IPv6 bans. Repeating it preserved the master PID. |
| [Ansible and HAProxy](benchmarks/crowdsec/deployment/ansible.jsonl) | All 22,500 mixed requests to the three-origin pool completed with their expected status. One failing canary rolled back and stopped the batch. This exercise invoked the playbook directly. |
| [End-to-end controller](benchmarks/crowdsec/deployment/rollout.jsonl) | The final run completed all 6,250 direct and 45,000 load-balanced requests with zero errors or missed sends. Request p99 was 4.16 ms and 4.91 ms respectively. The deliberately broken candidate received no user traffic in the HAProxy pool. The other two origins completed preflight and did not install it. |
| [Legacy installer](benchmarks/crowdsec/deployment/legacy.jsonl) | Compatible activation, explicit rollback and failed initialization recovery passed. |
| [Fleet](benchmarks/crowdsec/deployment/fleet.jsonl) and [bulk deployment](benchmarks/crowdsec/deployment/fleet-scale.jsonl) | Three origins verified revision 6. One origin reconciled 100,000 entries in 75.17 seconds and verified a subsequent clear in 14.94 seconds. |
| [Recovery](benchmarks/crowdsec/deployment/recovery.json) | Initial readiness took 5.11 seconds. Two capacity rejections retained all 100,000 entries. Worker replacement took 4.33 seconds. A filter change removed and restored the policy. |
| [Application integration](benchmarks/crowdsec/deployment/laravel.json) | Real Lua enforcement, expiry, ranges, removal, a separate owner's decision and API recovery passed. The PHP suite passed 48 tests with 168 assertions and PHPStan reported no errors. |
| Release automation | Workflow lint, Ansible inventory and syntax checks, shell and PHP syntax, and systemd unit verification passed. The exercise used existing local Nginx dependencies and a test user unit. System package installation, root boot integration, remote SSH, real proxy identities, production monitoring and GitHub-hosted promotion require validation in the target environment. |

### Continuous traffic and long tests

The [second soak](benchmarks/crowdsec/deployment/stopped-soak.json) recorded 3 hours 7 minutes of traffic at the 100,000-IP limit, toggling one entry. All 1,048 periodic samples reported ready with zero policy rejections. Three Nginx reloads took 4.83–5.03 seconds each. The nine sync failures coincided with three deliberate API outages. The service was already inactive at closeout. No final request totals were available for this run.

The [first soak](benchmarks/crowdsec/deployment/interrupted-soak.json) stopped after 2 hours 20 minutes of active work because the host had suspended twice. It has no qualifying result. The runner now inhibits automatic system idle during the test service's lifetime. It also compares Linux uptime with monotonic time and rejects a run if the host suspends for more than one second. Keep the host powered, awake and available for the full duration.

The [rollout lab](../examples/crowdsec/rollout.php) uses a synthetic client header on loopback for randomized traffic. Independent allow and deny probes use actual client addresses. The long response runs across a graceful reload. A separate fault test stops the installer after it switches the active link. The control group for deployment consists of the other two healthy origins. A minimum of two remaining hosts is enforced by the local HAProxy adapter.

## Running the current release gates

The full qualification command below runs the installer tests, disposable integration tests, seven-round performance matrix and 24-hour soak. The final marker requires both long tests to pass and the package to be byte-identical after the run. Use a dedicated Linux test host with a running user systemd manager and the prerequisites in the [operator guide](bouncer-deployment.md#routine-releases).

```sh
export WAFFY_CROWDSEC_LUA_LIB="$(realpath ../lua-cs-bouncer/lib)"
examples/crowdsec/fetch
examples/crowdsec/fetch-haproxy
examples/crowdsec/qualify-release /absolute/new-evidence-directory
```

A smoke result, a deployment rehearsal, or a partial soak cannot certify the [release thresholds](fleet.md#qualification).
