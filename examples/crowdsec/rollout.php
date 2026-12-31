<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require __DIR__ . '/qualification.php';

umask(0022);
$runtime = CrowdSecLab::NGINX;
$fork = dirname(realpath((string) getenv('WAFFY_CROWDSEC_LUA_LIB')) ?: '');
$installer = "$fork/bin/waffy-bouncer";
$haproxy = "$runtime/../haproxy/usr/sbin/haproxy";
if (!is_file($installer) || !is_executable($haproxy)) {
    throw new RuntimeException('Set WAFFY_CROWDSEC_LUA_LIB and run fetch-haproxy.');
}

function localPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
    fclose($socket);
    return $port;
}

function deploymentProcess(array $command, int $timeout = 180): Process
{
    global $runtime;
    return (new Process($command, null, ['LD_LIBRARY_PATH' => "$runtime/usr/lib/x86_64-linux-gnu"]))
        ->setTimeout($timeout);
}

function runDeploy(array $command, bool $success = true): string
{
    $process = deploymentProcess($command);
    if (($process->run() === 0) !== $success) {
        throw new RuntimeException($process->getOutput() . $process->getErrorOutput());
    }
    return $process->getOutput();
}

function assertDeploy(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function deploymentArgs(CrowdSecLab $lab, string $action, string $release = ''): array
{
    global $installer, $dir;
    $args = [$installer, 'managed', $action, "$lab->dir/deploy.json", '--observe', '1'];
    if ($release !== '') {
        array_push($args, '--release', $release, '--artifact', "$dir/$release.tgz");
    }
    return $args;
}

function createRelease(string $release, bool $broken = false): void
{
    global $fork, $dir, $installer;
    $path = "$dir/build-$release";
    $fs = new Filesystem();
    mkdir($path);
    foreach (['lib', 'templates', 'bin'] as $part) {
        $fs->copyDirectory("$fork/$part", "$path/$part");
    }
    copy("$fork/LICENSE", "$path/LICENSE");
    file_put_contents("$path/lib/plugins/crowdsec/release.lua", "return \"$release\"\n");
    if ($broken) {
        // Test recovery when the candidate management listener is unavailable.
        $lua = "$path/lib/plugins/crowdsec/health.lua";
        file_put_contents($lua, str_replace('function M.serve(conf, route)',
            'function M.serve(conf, route) if route == "status" then return ngx.exit(503) end', file_get_contents($lua)));
    }
    runDeploy(["python3", "$path/bin/waffy-bouncer", 'build', "$dir/$release.tgz"]);
    runDeploy([$installer, 'sign', "$dir/$release.tgz", '--key', "$dir/signing.pem",
        '--release', $release, '--revision', str_repeat('a', 40), '--nginx-version', CrowdSecLab::nginxVersion(),
        '--modules', CrowdSecLab::NGINX . '/modules']);
}

function configureOrigin(CrowdSecLab $lab): void
{
    global $runtime, $dir;
    $lab->setup();
    $lab->client()->addMany(['127.0.0.3', '::1', '192.0.2.0/24', '2001:db8:1::/64']);
    $root = "$lab->dir/install";
    mkdir($root, 0755);
    $mgmt = localPort();
    $template = file_get_contents(__DIR__ . '/../../deploy/ansible/roles/waffy_bouncer/templates/http.conf.j2');
    $template = strtr($template, [
        '{{ waffy_port }}' => $mgmt,
        '{{ waffy_decision_mib }}' => 16,
        '{{ waffy_credentials }}' => "$lab->dir/bouncer.conf",
        '{{ waffy_dependencies }}' => "$runtime/modules/lua",
    ]);
    file_put_contents("$lab->dir/http.in", str_replace(';;";',
        ";$runtime/usr/share/lua/5.1/?.lua;$runtime/usr/share/lua/5.1/?/init.lua;;\";", $template));
    $lib = "$runtime/usr/lib";
    file_put_contents("$lab->dir/nginx.conf", <<<NGINX
load_module "$runtime/modules/ndk_http_module.so";
load_module "$runtime/modules/ngx_http_lua_module.so";
pid nginx.pid;
daemon off;
error_log $lab->dir/nginx.log warn;
worker_processes 2;
events { worker_connections 512; }
http {
    access_log off;
    client_body_temp_path body;
    fastcgi_temp_path fastcgi;
    scgi_temp_path scgi;
    proxy_temp_path proxy;
    uwsgi_temp_path uwsgi;
    lua_package_cpath "$lib/x86_64-linux-gnu/lua/5.1/?.so;;";
    include $root/current/http.conf;
    server {
        listen 127.0.0.1:$lab->port;
        listen [::1]:$lab->port;
        root $lab->dir;
        add_header X-Worker \$pid always;
        location = /plain { try_files /allowed =404; }
        location = /sample {
            error_log /dev/null emerg;
            access_by_lua_block { require("crowdsec").Allow(ngx.var.http_x_lab_ip) }
            try_files /allowed =404;
        }
        location = /long {
            access_by_lua_block { require("crowdsec").Allow(ngx.var.remote_addr) }
            content_by_lua_block { ngx.say("begin") ngx.flush(true) ngx.sleep(5) ngx.say("end") }
        }
        location / {
            access_by_lua_block { require("crowdsec").Allow(ngx.var.remote_addr) }
            try_files /allowed =404;
        }
    }
}
NGINX);
    $settings = [
        'modules' => "$runtime/modules", 'nginx' => "$runtime/usr/sbin/nginx", 'prefix' => $lab->dir, 'config' => "$lab->dir/nginx.conf",
        'template' => "$lab->dir/http.in", 'root' => $root, 'port' => $mgmt, 'timeout' => 7,
        'public_key' => "$dir/verify.pem", 'watch_files' => ["$lab->dir/bouncer.conf"], 'topology' => 'standalone',
        'probes' => [
            ['url' => "http://127.0.0.1:$lab->port/", 'source' => '127.0.0.1', 'expect' => 200, 'max_ms' => 500],
            ['url' => "http://127.0.0.1:$lab->port/", 'source' => '127.0.0.3', 'expect' => 403, 'max_ms' => 500],
            ['url' => "http://[::1]:$lab->port/", 'source' => '::1', 'expect' => 403, 'max_ms' => 500],
        ],
    ];
    file_put_contents("$lab->dir/deploy.json", json_encode($settings, JSON_THROW_ON_ERROR));
}

function startWorkload(int $port, int $seconds): Process
{
    global $dir;
    $process = new Process(["$dir/traffic", (string) $port, 'mixed', 'sample', '0', (string) $seconds,
        '12', '250', 'scheduled'], $dir, ['GOMAXPROCS' => '2']);
    $process->setTimeout($seconds + 10)->start();
    assertDeploy($process->waitUntil(static fn ($type, $text) => str_contains($text, 'ready')), 'generator failed');
    return $process;
}

function verifyWorkload(Process $process, int $seconds, string $scenario): void
{
    assertDeploy($process->isRunning(), 'traffic window too short');
    $result = collectTraffic($process);
    assertDeploy($result['Requests'] === $seconds * 250, 'missing scheduled response');
    evidence(compact('scenario', 'result'));
}

function currentRelease(CrowdSecLab $lab, string $expected): void
{
    assertDeploy(readlink("$lab->dir/install/current") === $expected, 'unexpected generation');
    expectStatus($lab, '127.0.0.1', 200);
    expectStatus($lab, '127.0.0.3', 403);
    expectStatus($lab, '::1', 403);
}

$labs = [];
$proxy = $traffic = $interrupted = null;
try {
    $lab = $labs[] = new CrowdSecLab();
    $dir = $lab->dir;
    $old = '0.0.1-lab';
    $bad = '9.9.9-bad';
    $candidate = trim(str_replace(['return ', '"'], '', file_get_contents("$fork/lib/plugins/crowdsec/release.lua")));
    runDeploy(['openssl', 'genpkey', '-algorithm', 'Ed25519', '-out', "$dir/signing.pem"]);
    runDeploy(['openssl', 'pkey', '-in', "$dir/signing.pem", '-pubout', '-out', "$dir/verify.pem"]);
    createRelease($old);
    createRelease($candidate);
    createRelease($bad, true);
    runDeploy([$installer, 'build', "$dir/original.tgz"]);
    $sha = hash_file('sha256', "$dir/original.tgz");
    assertDeploy($sha === hash_file('sha256', "$dir/$candidate.tgz"), 'candidate mismatch');
    runDeploy(['go', 'build', '-o', "$dir/traffic", __DIR__ . '/traffic.go']);
    file_put_contents("$dir/traffic.txt", "198.51.100.1 192.0.2.17\n2001:db8:2::1 2001:db8:1::3\n");
    configureOrigin($lab);
    runDeploy(deploymentArgs($lab, 'plan', $old));
    assertDeploy(!file_exists("$dir/install/current") && !file_exists("$dir/install/$old"), 'plan mutated live state');
    runDeploy(deploymentArgs($lab, 'enroll', $old));
    $lab->launchNginx();
    runDeploy(deploymentArgs($lab, 'verify'));
    $traffic = startWorkload($lab->port, 25);
    $long = deploymentProcess(['curl', '--noproxy', '*', '-fsSN', "http://127.0.0.1:$lab->port/long"]);
    $long->start();
    assertDeploy($long->waitUntil(static fn ($type, $text) => str_contains($text, 'begin')), 'long request failed');
    runDeploy(deploymentArgs($lab, 'apply', $candidate));
    assertDeploy($long->wait() === 0 && $long->getOutput() === "begin\nend\n", 'dropped response');
    $unchanged = runDeploy(deploymentArgs($lab, 'apply', $candidate));
    assertDeploy(str_contains($unchanged, '"unchanged"'), 'repeat was not idempotent');
    runDeploy(deploymentArgs($lab, 'rollback'));
    currentRelease($lab, $old);
    $lab->client()->addDeny('127.0.0.4');
    waitStatus($lab, '127.0.0.4', 403);
    $lab->stopApi();
    sleep(2);
    expectStatus($lab, '127.0.0.4', 403);
    $lab->startApi();
    runDeploy(deploymentArgs($lab, 'verify'));
    verifyWorkload($traffic, 25, 'one origin, upgrade, long connection, rollback, policy change and outage');
    runDeploy(deploymentArgs($lab, 'apply', $bad), false);
    currentRelease($lab, $old);
    assertDeploy(!file_exists("$dir/install/.transaction.json"), 'failed recovery');
    $interrupted = deploymentProcess(deploymentArgs($lab, 'apply', $bad));
    $interrupted->start();
    $deadline = time() + 10;
    while ($interrupted->isRunning() && readlink("$dir/install/current") !== $bad && time() < $deadline) {
        usleep(50000);
    }
    assertDeploy(readlink("$dir/install/current") === $bad, 'candidate never selected');
    $interrupted->signal(SIGKILL);
    $interrupted->wait();
    runDeploy(deploymentArgs($lab, 'recover'));
    currentRelease($lab, $old);
    evidence(['release' => $candidate, 'sha256' => $sha, 'offline_plan' => true, 'rollback_without_status' => true,
        'killed_installer_recovered' => true, 'idempotent' => true]);

    $port = localPort();
    $config = "global\n    stats socket $dir/admin.sock level admin\n    nbthread 1\ndefaults\n    mode http\n"
        . "    timeout connect 2s\n    timeout client 20s\n    timeout server 20s\n"
        . "frontend public\n    bind 127.0.0.1:$port\n    default_backend pool\nbackend pool\n    balance roundrobin\n";
    for ($i = 0; $i < 3; ++$i) {
        if ($i !== 0) {
            $node = $labs[] = new CrowdSecLab();
            configureOrigin($node);
            runDeploy(deploymentArgs($node, 'enroll', $old));
            $node->launchNginx();
            runDeploy(deploymentArgs($node, 'verify'));
        }
        $node = $labs[$i];
        $file = "$node->dir/deploy.json";
        $settings = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $settings['topology'] = 'haproxy';
        $settings['haproxy'] = ['socket' => "$dir/admin.sock", 'backend' => 'pool', 'server' => "host$i",
            'min_remaining' => 2, 'drain_seconds' => 10];
        file_put_contents($file, json_encode($settings, JSON_THROW_ON_ERROR));
        $config .= "    server host$i 127.0.0.1:$node->port check inter 250ms rise 1 fall 2\n";
    }
    file_put_contents("$dir/haproxy.cfg", $config);
    $proxy = deploymentProcess([$haproxy, '-db', '-f', "$dir/haproxy.cfg"]);
    $proxy->setTimeout(null)->start();
    sleep(1);
    assertDeploy($proxy->isRunning(), $proxy->getErrorOutput());
    $hosts = [];
    foreach ($labs as $index => $node) {
        $hosts["host$index"] = ['ansible_connection' => 'local', 'ansible_python_interpreter' => '/usr/bin/python3',
            'waffy_become' => false, 'waffy_admin' => "$node->dir/inbox", 'waffy_settings' => "$node->dir/deploy.json",
            'waffy_tool' => $installer, 'waffy_canary_seconds' => 1, 'waffy_observe_seconds' => 1];
    }
    file_put_contents("$dir/inventory.yml", json_encode(['waffy_origins' => ['hosts' => $hosts]], JSON_THROW_ON_ERROR));
    putenv("WAFFY_CONTROLLER_LOCK=$dir/rollout.lock");
    $play = static fn (string $release): array => [__DIR__ . '/../../deploy/rollout', "$dir/inventory.yml", 'apply',
        "$dir/$release.tgz", $release];
    $traffic = startWorkload($port, 180);
    runDeploy($play($candidate));
    $failed = runDeploy($play($bad), false);
    assertDeploy(str_contains($failed, 'admission timed out') && str_contains($failed, 'restored'),
        'expected canary rollback ' . substr($failed, -1500));
    // Group preflight transfers the archive to every origin, without installing it.
    assertDeploy(!file_exists($labs[1]->dir . "/install/$bad")
        && !file_exists($labs[2]->dir . "/install/$bad"), 'failed canary did not stop rollout');
    foreach ($labs as $node) {
        currentRelease($node, $candidate);
        assertDeploy(!file_exists("$node->dir/install/.transaction.json"), 'canary remained unverified');
    }
    $socket = stream_socket_client("unix://$dir/admin.sock");
    fwrite($socket, "show stat\n");
    stream_socket_shutdown($socket, STREAM_SHUT_WR);
    $stats = stream_get_contents($socket);
    fclose($socket);
    assertDeploy(preg_match_all('/^pool,host[0-2],(?:[^,\n]*,){15}UP,/m', $stats) === 3, 'pool incomplete after rollback');
    verifyWorkload($traffic, 180, 'three origins, Ansible, HAProxy, failed canary isolated and rollback verified');
} finally {
    $interrupted?->stop(1);
    $traffic?->stop(1);
    $proxy?->stop(2);
    foreach ($labs as $lab) {
        $lab->close();
    }
}
