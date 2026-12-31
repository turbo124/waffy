<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require __DIR__ . '/qualification.php';

// A private, unprivileged systemd user unit. No global Nginx configuration changes.
umask(0022);
$runtime = CrowdSecLab::NGINX;
$fork = dirname(realpath((string) getenv('WAFFY_CROWDSEC_LUA_LIB')) ?: '');
$installer = "$fork/bin/waffy-bouncer";
if (!is_file($installer)) {
    throw new RuntimeException('Set WAFFY_CROWDSEC_LUA_LIB.');
}
$vanilla = in_array('--vanilla', $argv, true);
$lab = new CrowdSecLab();
$dir = $lab->dir;
$unit = 'waffy-enroll-' . bin2hex(random_bytes(7));
$nginx = "$runtime/usr/sbin/nginx";
$key = '';
$run = static function (array $cmd, bool $success = true) use (&$key, $runtime): string {
    $p = new Process($cmd, null, ['WAFFY_TEST_STREAM' => $key,
        'LUA_CPATH' => "$runtime/usr/lib/x86_64-linux-gnu/lua/5.1/?.so;;",
        'LD_LIBRARY_PATH' => "$runtime/usr/lib/x86_64-linux-gnu"]);
    $p->setTimeout(240);
    $result = $p->run();
    $output = str_replace($key, '[redacted]', $p->getOutput() . $p->getErrorOutput());
    if (($result === 0) !== $success) {
        throw new RuntimeException(substr($output, -2400));
    }
    return $output;
};
try {
    $lab->setup();
    $lab->client()->addMany(['127.0.0.3', '::1']);
    preg_match('/^API_KEY=(.+)$/m', file_get_contents("$dir/bouncer.conf"), $m);
    $key = $m[1];
    $files = new Filesystem();
    $files->copyDirectory("$runtime/modules", "$dir/modules");
    mkdir("$dir/startup");
    mkdir("$dir/stock");
    $lib = "$runtime/usr/lib";
    $old = "$dir/stock/bouncer.conf";
    file_put_contents($old, <<<NGINX
lua_package_path "$dir/modules/lua/?.lua;;";
lua_shared_dict crowdsec_cache 50m;
init_by_lua_block { assert(require("crowdsec").init("$dir/bouncer.conf", "crowdsec-nginx-bouncer/v1.2.6")) }
init_worker_by_lua_block { require("crowdsec").SetupStream() }
access_by_lua_block { require("crowdsec").Allow(ngx.var.remote_addr) }
NGINX);
    $startup = "$dir/startup/modules.conf";
    file_put_contents($startup, <<<NGINX
load_module "$runtime/modules/ndk_http_module.so";
load_module "$runtime/modules/ngx_http_lua_module.so";
NGINX);
    $retire = [$startup, $old];
    if ($vanilla) {
        unlink($startup);
        unlink($old);
        $retire = [];
    }
    file_put_contents("$dir/nginx.conf", <<<NGINX
include $dir/startup/*.conf;
pid nginx.pid;
daemon off;
error_log $dir/nginx.log warn;
worker_processes 2;
events { worker_connections 256; }
http {
    access_log off;
    client_body_temp_path body;
    fastcgi_temp_path fastcgi;
    scgi_temp_path scgi;
    proxy_temp_path proxy;
    uwsgi_temp_path uwsgi;
    include $dir/stock/*.conf;
    include $dir/site.conf;
}
NGINX);
    file_put_contents("$dir/site.conf", <<<NGINX
server {
    listen 127.0.0.1:$lab->port;
    listen [::1]:$lab->port;
    add_header X-Worker \$pid always;
    root $dir;
    location / { try_files /allowed =404; }
}
NGINX);
    $original = array_map('sha1_file', [...$retire, "$dir/nginx.conf", "$dir/site.conf"]);
    $run(['systemd-run', '--user', '--unit', $unit, "--working-directory=$dir",
        "--setenv=LUA_CPATH=$lib/x86_64-linux-gnu/lua/5.1/?.so;;",
        "--setenv=LD_LIBRARY_PATH=$lib/x86_64-linux-gnu", $nginx, '-p', "$dir/", '-c', "$dir/nginx.conf", '-e', 'stderr']);
    sleep(2);
    waitStatus($lab, '127.0.0.3', $vanilla ? 200 : 403);
    $run(['openssl', 'genpkey', '-algorithm', 'Ed25519', '-out', "$dir/sign.pem"]);
    $run(['openssl', 'pkey', '-in', "$dir/sign.pem", '-pubout', '-out', "$dir/public.pem"]);
    $release = explode(' ', $run([$installer, 'build', "$dir/bouncer.tgz"]))[0];
    $run([$installer, 'manifest', "$dir/bouncer.tgz", '--revision', str_repeat('b', 40),
        '--release', $release, '--nginx-version', CrowdSecLab::nginxVersion(),
        '--modules', CrowdSecLab::NGINX . '/modules']);
    $run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', "$dir/sign.pem", '-in', "$dir/bouncer.tgz.json",
        '-out', "$dir/bouncer.tgz.sig"]);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
    fclose($socket);
    $vars = ['ansible_connection' => 'local', 'ansible_python_interpreter' => '/usr/bin/python3',
        'waffy_become' => false, 'waffy_service_scope' => 'user', 'waffy_service' => $unit,
        'waffy_root' => "$dir/install", 'waffy_admin' => "$dir/admin", 'waffy_tool' => "$dir/bin/waffy-bouncer",
        'waffy_manage_modules' => true, 'waffy_nginx' => $nginx, 'waffy_prefix' => $dir, 'waffy_port' => $port,
        'waffy_config' => "$dir/nginx.conf", 'waffy_sites' => ["$dir/site.conf"], 'waffy_lapi_url' => $lab->url,
        'waffy_fork_bin' => "$fork/bin", 'waffy_public_key' => "$dir/public.pem", 'waffy_retire' => $retire,
        'waffy_decision_mib' => 16, 'waffy_topology' => 'standalone', 'waffy_offline' => true,
        'waffy_stream_key' => "{{ lookup('env', 'WAFFY_TEST_STREAM') }}",
        'waffy_probes' => [
            ['url' => "http://127.0.0.1:$lab->port/", 'source' => '127.0.0.1', 'expect' => 200, 'max_ms' => 500],
            ['url' => "http://127.0.0.1:$lab->port/", 'source' => '127.0.0.3', 'expect' => 403, 'max_ms' => 500],
        ]];
    file_put_contents("$dir/hosts.yml", json_encode(['waffy_origins' => ['hosts' => ['lab' => $vars]]], JSON_THROW_ON_ERROR));
    $cmd = [__DIR__ . '/../../deploy/rollout', "$dir/hosts.yml", 'enroll', "$dir/bouncer.tgz", $release];
    $master = file_get_contents("$dir/nginx.pid");
    // Reject unsigned material before editing any site.
    $sig = file_get_contents("$dir/bouncer.tgz.sig");
    file_put_contents("$dir/bouncer.tgz.sig", 'invalid');
    $result = $run($cmd, false);
    if (!str_contains($result, 'manifest signature mismatch') || $master !== file_get_contents("$dir/nginx.pid")
        || glob("$dir/admin/previous-*")) {
        throw new RuntimeException('Unauthenticated enrollment reached the backup step. ' . substr($result, -1000));
    }
    file_put_contents("$dir/bouncer.tgz.sig", $sig);
    // Fail after editing the config. Retain the stock master and restore the files.
    $valid = file_get_contents("$dir/hosts.yml");
    $invalid = json_decode($valid, true, flags: JSON_THROW_ON_ERROR);
    $invalid['waffy_origins']['hosts']['lab']['waffy_port'] = 99999;
    file_put_contents("$dir/hosts.yml", json_encode($invalid, JSON_THROW_ON_ERROR));
    $result = $run($cmd, false);
    file_put_contents("$dir/hosts.yml", $valid);
    if (!str_contains($result, 'Enrollment failed.') || $master !== file_get_contents("$dir/nginx.pid")
        || $original !== array_map('sha1_file', [...$retire, "$dir/nginx.conf", "$dir/site.conf"])) {
        throw new RuntimeException("Stock recovery was not verified.\n" . substr($result, -1600));
    }
    waitStatus($lab, '127.0.0.3', $vanilla ? 200 : 403);
    evidence(['rejected_unsigned' => true, 'config_restored' => true, 'stock_enforcing' => !$vanilla, 'unnecessary_restart' => false]);
    $run($cmd);
    $master = file_get_contents("$dir/nginx.pid");
    $run($cmd);
    if ($master !== file_get_contents("$dir/nginx.pid") || is_file($old)
        || readlink("$dir/install/current") !== $release) {
        throw new RuntimeException('Enrollment changed an already verified generation.');
    }
    expectStatus($lab, '127.0.0.1', 200);
    expectStatus($lab, '127.0.0.3', 403);
    expectStatus($lab, '::1', 403);
    evidence(['nginx' => CrowdSecLab::nginxVersion(), 'vanilla' => $vanilla, 'enrolled' => $release, 'repeat_preserved_master' => true, 'allowed' => 200, 'ipv4' => 403, 'ipv6' => 403]);
} finally {
    (new Process(['systemctl', '--user', 'stop', "$unit.service"]))->run();
    $lab->close();
}
