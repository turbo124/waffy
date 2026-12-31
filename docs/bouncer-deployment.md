# Deploying the signed Waffy Lua bouncer

**Release candidate for staging.** The [controller](../deploy/rollout) and [Ansible role](../deploy/ansible/roles/waffy_bouncer/tasks/main.yml) manage Linux Nginx origins running the IP-only Lua fork. The fork supplies the installer, Ed25519 manifest verification, change journal, traffic checks and HAProxy integration. Review the [deployment evidence](bouncer-qualification.md) before promotion.

Use the deployment job when the Lua software changes. Ordinary bans, removals and expiry continue through the CrowdSec stream and require no Nginx reload. [Fleet](fleet.md) remains the policy writer when enabled. The deployer never rewinds its database, changes Cloudflare or restores an old ban list.

## Ubuntu 26.04 and nginx.org stable

The managed profile targets **Ubuntu 26.04 LTS (Resolute), amd64, nginx.org stable 1.30.x**. The [package lock](../deploy/nginx/resolute.json) records the exact Debian revision, server binary, source archive and signing key checksums. The server is the unmodified [official Nginx package](https://nginx.org/en/linux_packages.html#Ubuntu). Ubuntu's [Lua module](https://packages.ubuntu.com/resolute/libnginx-mod-http-lua) depends on Ubuntu's own Nginx ABI. Mixing it with the nginx.org server can replace or break the server.

The [builder](../deploy/nginx/build) compiles only NDK and HTTP Lua as dynamic modules against matching nginx.org sources. It takes those components and the paired Lua libraries from [OpenResty 1.31.9.1](https://openresty.org/en/download.html). That distribution includes ngx_lua 0.10.32rc8 and lua-resty-core 0.1.35rc3. Test these versions on staging before approval. Production uses Ubuntu's LuaJIT and OpenSSL packages. Keep build tools off the origin.

The [daily check](../.github/workflows/nginx.yml) verifies the nginx.org stable InRelease signature with the pinned official key, compares package and source metadata, and fails on a changed lock. Monitor failures for security updates. The job also tests the installation twice in a disposable Ubuntu 26.04 container when the lock matches. Run these checks in the Waffy checkout.

```sh
deploy/nginx/track check
# To propose a newer stable 1.30.x package for review
deploy/nginx/track update
git diff -- deploy/nginx/resolute.json
```

Review key rotations, unexpected package replacements and new stable series manually. The update command changes only the checkout. The role pins the exact server package at enrollment in `/etc/apt/preferences.d/00-waffy-nginx`. **Unattended Nginx security updates are held back by this pin.** Assign an operator to review alerts and promptly qualify fixes. Build and qualify the new runtime, enroll a fresh origin off traffic, verify probes and cut over. Keep the previous origin available for rollback. Use a new release identifier and a consistent compiler environment. A different server or module digest requires a fresh enrollment even if the Lua code is unchanged.

## Choose the traffic path

| Origin | Initial migration | Compatible releases |
| --- | --- | --- |
| HAProxy pool | Bring up a replacement off traffic or drain an existing origin first. Keep spare capacity until it passes direct probes. | The installer checks healthy capacity, puts one server into maintenance, waits for connections to finish, reloads it, verifies it and rejoins it. |
| Single public Nginx | Use temporary replacement capacity or schedule an interruption to change masters. | In-place graceful reload. Verify the new workers with real requests and revert on failure. An in-place canary can expose users to a bad release. |
| External load balancer | Use its own off-traffic replacement and admission process. | The included adapter controls one HAProxy runtime socket per target. Integrate other balancers separately before using automatic routing. |
| Containers or Kubernetes | Use the same verified bundle in an immutable image and warm a separate instance. | Image promotion and Kubernetes automation are outside this host role. |

A [graceful Nginx reload](https://nginx.org/en/docs/control.html) preserves established connections while workers retire. [Lua shared dictionaries](https://github.com/openresty/lua-nginx-module#init_by_lua_block) survive compatible reloads. First installation, migration from stock, stream mode or shared zone changes, incompatible cache formats and runtime changes require a separately rehearsed migration onto a fresh master. The upgrade job rejects incompatible releases.

A true cold start currently returns 503 until a complete policy is published. Warm a replacement while the old origin still serves traffic. The [10,000-host comparison](crowdsec-compare-10000.md) measured 1.36 seconds to first policy with a populated Local API. An unavailable API can extend that wait indefinitely. The delivered profile sets `STALE_ACTION=serve` to apply the last published decisions until they expire during a warm outage. Keep liveness independent of stream readiness. Never switch a serving enforcer to shadow as a recovery action.

## One-time operator setup

1. Use a trusted controller with Bash, flock, Python 3 and Ansible Core 2.20 for Resolute. Keep real inventories outside Git. Start from [inventory.example.yml](../deploy/ansible/inventory.example.yml). The first host is the canary. Use a single controller and a consistent lock path across its jobs.
2. Prepare a protected offline inventory containing only the origin being enrolled. Set `waffy_offline: true` **after** confirming it cannot receive user traffic. Check Nginx config file ownership and trusted proxy handling. Provide one regular file per protected server, each with a single explicit `server {` line. Supply the main config with a single `http {` line. Review location-level access overrides and early returns. List stock include files to remove explicitly in `waffy_retire`. The role does not guess which unrelated files to delete.
3. On the offline Ubuntu origin, enable `waffy_install_dependencies`. Provide Python 3, python3-apt, CA certificates, Ubuntu main and universe. Use either no nginx.org source or the [official stable one-line source](https://nginx.org/en/linux_packages.html#Ubuntu) in `/etc/apt/sources.list.d/nginx.list` with the original scoped keyring. The role rejects other suites, duplicate source locations, conflicting installations and an unexpected server binary. Start with a matching vanilla install and a site such as `/etc/nginx/conf.d/application.conf`. If a different version is already installed, use a replacement host. Set `waffy_topology: standalone` and omit the HAProxy settings for a single server. Confirm memory capacity for both policy banks and overlapping workers. The role uses four zones with 192 MiB for decisions by default.
4. Provision the [dedicated Local API and identity](fleet.md#deployment-model) first. Use separate stream keys for concurrently running masters. Supply `waffy_stream_key` through a protected lookup and `waffy_lapi_url` over loopback. Import existing desired policy before enabling Fleet reconciliation. Configure a controlled allowed source and an already banned source for a known HTTP 200 resource. The example addresses are placeholders. Test both address families in service. Do not submit users' addresses as canaries.
5. Provision a reviewed copy of the fork's `bin` directory and the Ed25519 public key on the controller independently of the artifact download. The host role installs `waffy-bouncer`, `waffy_deploy.py` and `waffy_traffic.py` together. Keep the signing key off origins and the controller. Deploy host tooling changes through the trusted provisioning channel. Lua upgrades only install signed bundles.
6. For the HAProxy profile, provide a private local [Runtime API socket](https://docs.haproxy.org/2.8/management.html) with administrative permission, the backend, server and minimum count of other healthy active servers. An authenticated tunnel to a remote socket is possible. The adapter uses maintenance mode to stop sticky clients from reconnecting, then waits for zero sessions and queued requests. Set the deadline to suit long-lived connections. Capacity is counted in servers. Confirm separately that the remaining machines can handle peak traffic. Do not use this adapter where multiple independent balancers or another controller can change the same server concurrently.
7. Configure the optional hooks in the inventory. Each is an absolute command with arguments, executed without a shell on the origin. The monitoring hook must return nonzero on unavailable telemetry, breached latency or error budgets, or failed public-route checks. The Fleet hook should return the JSON from `bin/waffy-fleet status` for this target over a read-only authenticated channel. Keep the policy database on its controller. An empty hook list disables that check. Use both for managed production deployments.

The role keeps credentials under `/etc/waffy-bouncer`, outside the signed code tree. Keep the loopback management port private. Do not place an untrusted workload on the same network namespace. The real-client probes use curl with explicit source addresses and optional DNS overrides. A protected origin check must reach Nginx directly without an intervening edge denial.

## First installation

Keep the signed release files together. Initial enrollment needs `bouncer.tgz`, `bouncer.tgz.json`, `bouncer.tgz.sig` and `bouncer.tgz.modules.tgz`. The installer authenticates both archives and checks the server binary before loading modules. For a private staging build, run the following from Waffy on a trusted builder with an Ed25519 staging key. Use the gated workflow for promotion.

```sh
deploy/nginx/track check
examples/crowdsec/fetch
fork=../lua-cs-bouncer
"$fork/bin/waffy-bouncer" build /tmp/bouncer.tgz
"$fork/bin/waffy-bouncer" sign /tmp/bouncer.tgz --release "$RELEASE" \
  --key "$STAGING_KEY" --revision "$(git -C "$fork" rev-parse HEAD)" \
  --nginx-version "$(deploy/nginx/track version)" \
  --modules examples/crowdsec/.runtime/resolute/modules
```

From Waffy on the controller, run the offline enrollment once per new origin.

```sh
deploy/rollout /etc/waffy-controller/offline.yml enroll /tmp/bouncer.tgz "$RELEASE"
deploy/rollout /etc/waffy-controller/offline.yml verify
```

The role authenticates the artifact before editing the site files. It preserves original configuration under a private `previous-*` directory, manages a dedicated HTTP include and access hooks, tests the candidate and starts a fresh master. A handled failure restores the original Nginx configuration and previous service state. The repository, package pin, dependencies and staged files remain on the offline host. Enrollment does not place an offline machine into the public pool. Verify external traffic routing and existing IP protections before admitting it. Repeat enrollment for the same version verifies the active generation without restarting it.

An interrupted first installation can require restoring the saved files from the controller's Ansible log and the host backup directory. Keep the host isolated during that recovery. The automatic journal and timer cover subsequent compatible upgrades. The local migration test uses an isolated systemd user unit with existing dependencies. Only system-scope enrollment installs boot recovery services.

## Routine releases

The [GitHub Actions workflow](../.github/workflows/bouncer.yml) runs from Waffy's default branch. Supply the release and reviewed fork commit matching protected tag `waffy-v<release>`. Configure the repository variable `WAFFY_FORK_REPOSITORY` and, for private source, a read-only `FORK_READ_TOKEN`. Restrict runner groups and deployment environments to reviewed sources. Require production approval in the [environment settings](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments).

| Job | Prerequisite | Result |
| --- | --- | --- |
| Qualification | Dedicated unprivileged Ubuntu 26.04 amd64 runner with build-essential, libpcre2-dev, zlib1g-dev, GnuPG and gpgv in group `waffy-qualification`, environment `bouncer-qualification`, working user systemd manager, Test::Nginx and TLS fixtures used by the Lua suite, PHP development tools, Composer, Go 1.22+, Ansible, curl, OpenSSL, liblua5.4-0 and four physical cores. | Verify commit and tag, run unit, migration, integration, continuous-traffic, performance and 24-hour tests. Require passing final summaries and unchanged bundle bytes. |
| Signing | Protected `bouncer-signing` environment with secret `BOUNCER_ED25519_PEM` on a separate GitHub-hosted runner. | Verify release, source and digest. Sign the manifest with OpenSSL without running fork code. |
| Staging | Group `waffy-staging`, environment `bouncer-staging` and protected controller inventory `/etc/waffy-controller/staging.yml`. | Preflight all origins, deploy one canary, then continue serially on success. |
| Production | Group `waffy-production`, environment `bouncer-production`, production inventory `/etc/waffy-controller/production.yml` and approval. | Deploy the exact signed artifact from staging. A failed host stops the batch. |

The long job uses a single transient user service and bounded polling steps to accommodate [Actions execution limits](https://docs.github.com/en/actions/reference/limits). Keep the runner alive and isolated for the whole qualification. A canceled, partial or failed run cannot issue a qualified artifact.

For the same operation on a private controller, use the signed archive and a protected inventory.

```sh
inventory=/etc/waffy-controller/staging.yml
deploy/rollout "$inventory" plan /srv/releases/bouncer.tgz "$RELEASE"
deploy/rollout "$inventory" apply /srv/releases/bouncer.tgz "$RELEASE"
deploy/rollout "$inventory" verify
```

`plan` transfers the signed files and tests a temporary candidate with [`nginx -t`](https://nginx.org/en/docs/switches.html) without switching live links. `apply` repeats group preflight, then holds the host lock across drain, switch, reload, admission and observation. Code and the rendered HTTP configuration share one immutable generation. Reusing a version for different contents fails. An identical active version is checked without reloading. The installer also checks watched site and credential files for drift. Rotate credentials, trust anchors and runtime dependencies separately with a reviewed migration.

Admission requires three successful samples across separate polls. The installer parses `/status` for release, changed policy version after reload, enabled, ready, fresh, enforcing state, cache headroom and absence of a sync error. HTTP 200 alone is insufficient. Known clients must receive 200 and 403 within their configured budgets. The installer allows 90 seconds for local checks and a separate 180 seconds for fresh Fleet verification when configured. The first host is observed for five minutes and subsequent hosts for 30 seconds by default.

## Failure handling

- A failed group preflight leaves all running generations unchanged. A bad canary restores the previous generation, retests, reloads and verifies before rejoining. Previously promoted hosts stay on their verified release. The remaining hosts stop.
- The system-scope role installs `waffy-before-start.service` to restore interrupted pointers before Nginx startup and `waffy-recover.timer` to check for abandoned transactions each minute. A live installer holds an exclusive host lock. Recovery never needs an initial response from the failed release.
- After a failed rollback, the installer leaves `.transaction.json` and stops automatic retries. Review the journal, Nginx logs and traffic state. Correct the underlying fault and use `waffy-bouncer managed repair /etc/waffy-bouncer/deploy.json` on that host. The installer will not take over an already drained origin for a new release.
- For an explicit rollback, use a **scoped inventory containing only hosts that need reversal**. Each host has its own `previous` link. Check that target first. A broad reversal after a partial deployment could move unaffected hosts to an unrelated version.
- If an origin cannot be verified, leave it out of rotation. On a standalone host preserve serving workers and investigate. Do not repeatedly restart a service whose upstream policy source is unavailable.

```sh
deploy/rollout /etc/waffy-controller/affected.yml recover
deploy/rollout /etc/waffy-controller/affected.yml rollback
```

The two commands are alternatives. Recovery reconciles an unfinished transaction. Explicit rollback switches an already committed release. Keep at least the current and previous generation locally. Retain CI results, Ansible event output, known-good configuration and trusted artifacts in the operator's release archive.
