<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\CrowdSec;

/** All processes, credentials, traffic and policy are disposable and local. */
final class CrowdSecLab
{
    public const MAX_DECISIONS = 100_000;
    private const ROOT = __DIR__ . '/.runtime';
    public const NGINX = self::ROOT . '/resolute';
    private const ENGINE = self::ROOT . '/crowdsec-v1.8.3/cmd';
    private const BOUNCER = self::ROOT . '/crowdsec-nginx-bouncer-v1.2.6/lua-mod';
    private const ENV = ['GOMAXPROCS' => '2', 'GOMEMLIMIT' => '1600MiB', 'CROWDSEC_DISABLE_USAGE_METRICS' => 'true'];

    public readonly string $dir;
    public readonly int $port;
    public readonly string $url;
    private ?Process $api = null;
    private ?Process $nginx = null;

    public function __construct(public readonly int $workers = 2, private readonly ?string $cpus = null)
    {
        if (posix_geteuid() === 0 || !is_executable(self::ENGINE . '/crowdsec/crowdsec')) {
            throw new RuntimeException('Run ./examples/crowdsec/fetch and run the lab as an unprivileged user.');
        }
        self::nginxVersion();
        $dir = $this->dir = sys_get_temp_dir() . '/waffy-cs-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create private lab directory.');
        }
        $ports = [stream_socket_server('tcp://127.0.0.1:0'), stream_socket_server('tcp://127.0.0.1:0')];
        $this->port = (int) explode(':', stream_socket_get_name($ports[0], false))[1];
        $address = stream_socket_get_name($ports[1], false);
        $this->url = "http://$address";
        foreach ($ports as $socket) {
            fclose($socket);
        }
        foreach (['data', 'hub', 'notifications', 'plugins'] as $sub) {
            mkdir("$dir/$sub", 0700);
        }
        file_put_contents("$dir/hub/.index.json", '{}');
        copy(self::ROOT . "/crowdsec-v1.8.3/config/profiles.yaml", "$dir/profiles.yaml");
        file_put_contents("$dir/simulation.yaml", "simulation: false\n");
        file_put_contents("$dir/allowed", "allowed\n");
        file_put_contents("$dir/geo.conf", '');
        file_put_contents("$dir/config.yaml", <<<YAML
common:
  daemonize: false
  log_media: stdout
  log_level: warning
  log_dir: $dir
config_paths:
  config_dir: $dir
  data_dir: $dir/data
  simulation_path: $dir/simulation.yaml
  hub_dir: $dir/hub
  index_path: $dir/hub/.index.json
  notification_dir: $dir/notifications
  plugin_dir: $dir/plugins
db_config:
  type: sqlite
  db_path: $dir/data/crowdsec.db
  use_wal: true
api:
  client:
    credentials_path: $dir/local.yaml
  server:
    listen_uri: $address
    log_level: warning
    profiles_path: $dir/profiles.yaml
    console_path: $dir/console.yaml
    trusted_ips: [127.0.0.1]
prometheus:
  enabled: false
pprof:
  enabled: false
YAML);
    }

    public static function nginxVersion(): string
    {
        $locked = json_decode(file_get_contents(__DIR__ . '/../../deploy/nginx/resolute.json'), true, flags: JSON_THROW_ON_ERROR);
        if (hash_file('sha256', self::NGINX . '/usr/sbin/nginx') !== $locked['binary_sha256']) {
            throw new RuntimeException('Unexpected Nginx binary. Run examples/crowdsec/fetch.');
        }

        return explode('-', $locked['package'])[0];
    }

    public function setup(): void
    {
        $this->cli('machines', 'add', 'waffy', '--auto', '-u', $this->url, '-f', "$this->dir/local.yaml");
        $key = $this->cli('bouncers', 'add', 'waffy-nginx', '-o', 'raw');
        $bouncer = self::BOUNCER;
        file_put_contents("$this->dir/bouncer.conf", <<<CONF
ENABLED=true
API_URL=$this->url
API_KEY=$key
MODE=stream
UPDATE_FREQUENCY=1
STREAM_REQUEST_TIMEOUT=60000
BOUNCING_ON_TYPE=ban
FALLBACK_REMEDIATION=ban
BAN_TEMPLATE_PATH=$bouncer/templates/ban.html
CONF . "\n");
        $this->startApi();
    }

    public function cli(string ...$args): string
    {
        $process = new Process([self::ENGINE . '/crowdsec-cli/cscli', '-c', "$this->dir/config.yaml", ...$args], $this->dir, self::ENV);
        $process->setTimeout(600);
        if ($process->run() !== 0) {
            throw new RuntimeException($process->getErrorOutput());
        }
        return trim($process->getOutput());
    }

    public function startApi(): void
    {
        $this->api = new Process([self::ENGINE . '/crowdsec/crowdsec', '-c', "$this->dir/config.yaml", '-no-cs', '-no-capi'], $this->dir, self::ENV);
        $this->api->setTimeout(null)->start();
        $this->waitFor($this->api, $this->url . '/health');
    }

    public function stopApi(): void
    {
        $this->api?->stop(10);
    }

    public function apiPid(): int
    {
        return $this->api->getPid() ?? throw new RuntimeException('LAPI stopped');
    }

    public function password(): string
    {
        if (!preg_match('/^password: (\S+)/m', file_get_contents("$this->dir/local.yaml"), $match)) {
            throw new RuntimeException('No machine password.');
        }
        return $match[1];
    }

    public function client(int $seconds = 14400): CrowdSec
    {
        return new CrowdSec($this->url, 'waffy', $this->password(), $seconds);
    }

    private function waitFor(Process $process, string $url): void
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300]);
        for ($i = 0; $i < 1500 && $process->isRunning(); ++$i) {
            if (curl_exec($curl) !== false && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200) {
                return;
            }
            usleep(20000);
        }
        throw new RuntimeException('Startup failed. ' . $process->getErrorOutput() . $process->getOutput());
    }

    /** Reload only the temporary Nginx child created by this lab. */
    public function reloadNginx(): void
    {
        $this->nginx->signal(SIGHUP);
    }

    /** Simulate an unexpected exit of the writer in this private lab only. */
    public function terminateWriter(): void
    {
        $master = $this->nginx?->getPid();
        $worker = (int) probe($this, path: 'writer')[2];
        if (!$master || $worker < 2
            || !preg_match("/^PPid:\s+$master$/m", (string) file_get_contents("/proc/$worker/status"))
            || !posix_kill($worker, SIGKILL)) {
            throw new RuntimeException('Could not verify or stop the lab writer.');
        }
    }

    public function startNginx(int $stockCacheMiB = 512, int $decisionCacheMiB = 192): void
    {
        $root = self::NGINX;
        $lib = "$root/usr/lib/x86_64-linux-gnu";
        $lua = self::NGINX . '/modules/lua';
        $zones = "lua_shared_dict crowdsec_cache {$stockCacheMiB}m;";
        $count = 'local data = ngx.shared.crowdsec_cache
                local prefix = "decision_cache/"';
        $management = '';
        $override = getenv('WAFFY_CROWDSEC_LUA_LIB');
        if ($override !== false && $override !== '') {
            $path = realpath($override);
            if (!$path || !preg_match('~^[/a-zA-Z0-9_. -]+$~D', $path)
                || !is_file("$path/crowdsec.lua") || !is_file("$path/plugins/crowdsec/decision_cache.lua")) {
                throw new RuntimeException('Expected the modified bouncer lib directory.');
            }
            if (str_starts_with($override, "$this->dir/") && preg_match('~^[/a-zA-Z0-9_.-]+$~D', $override)) {
                $path = $override; // Exercise release symlink changes across reloads.
            }
            $lua = "$path/?.lua;$lua";
            $management = <<<'LAB'
        location = /status { content_by_lua_block { require("crowdsec").policy("status") } }
        location = /metrics { content_by_lua_block { require("crowdsec").policy("metrics") } }
        location = /check {
            client_max_body_size 64k;
            client_body_buffer_size 64k;
            content_by_lua_block { require("crowdsec").policy("check") }
        }
LAB;
            $zones = "lua_shared_dict crowdsec_cache 1m;
    lua_shared_dict crowdsec_decisions {$decisionCacheMiB}m;
    lua_shared_dict crowdsec_metrics 2m;
    lua_shared_dict crowdsec_captcha 4m;";
            $count = 'local policy = require "plugins.crowdsec.decision_cache"
                local data = policy.data
                local prefix = policy.prefix(policy.version())';
        }
        $dir = $this->dir;
        $port = $this->port;
        file_put_contents("$dir/nginx.conf", <<<NGINX
load_module "$root/modules/ndk_http_module.so";
load_module "$root/modules/ngx_http_lua_module.so";
pid nginx.pid;
daemon off;
error_log $dir/nginx.log warn;
worker_processes $this->workers;
events { worker_connections 512; }
http {
    access_log off;
    client_body_temp_path body;
    fastcgi_temp_path fastcgi;
    scgi_temp_path scgi;
    proxy_temp_path proxy;
    uwsgi_temp_path uwsgi;
    lua_package_path "$lua/?.lua;$root/usr/share/lua/5.1/?.lua;$root/usr/share/lua/5.1/?/init.lua;;";
    lua_package_cpath "$lib/lua/5.1/?.so;;";
    $zones
    init_by_lua_block {
        local cs = require "crowdsec"
        assert(cs.init("$dir/bouncer.conf", "crowdsec-nginx-bouncer/v1.2.6"))
    }
    init_worker_by_lua_block {
        local cs = require "crowdsec"
        cs.SetupStream()
        if ngx.worker.id() == 0 then
            assert(ngx.shared.crowdsec_cache:safe_set("lab_writer", ngx.worker.pid()))
            cs.SetupMetrics()
        end
    }
    geo \$blocked { default 0; include geo.conf; }
    server {
        listen 127.0.0.1:$port;
        listen [::1]:$port;
        root $dir;
        add_header X-Worker \$pid always;
        open_file_cache max=16;
        $management
        # Only the disposable loopback benchmark accepts a synthetic address.
        location = /sample {
            error_log /dev/null emerg;
            access_by_lua_block { require("crowdsec").Allow(ngx.var.http_x_lab_ip) }
            try_files /allowed =404;
        }
        location = /plain-deny {
            return 403;
        }
        location = /cache-free {
            content_by_lua_block { ngx.say((ngx.shared.crowdsec_decisions or ngx.shared.crowdsec_cache):free_space()) }
        }
        # Lab-only observation. Keep the O(n) count outside timed traffic.
        location = /ready {
            content_by_lua_block {
                ngx.say(ngx.shared.crowdsec_cache:get("startup") == false and "ready" or "pending")
            }
        }
        location = /writer {
            content_by_lua_block {
                ngx.say(ngx.shared.crowdsec_cache:get("lab_writer"))
            }
        }
        location = /version {
            content_by_lua_block {
                ngx.say(ngx.shared.crowdsec_cache:get("policy/version") or "none")
            }
        }
        location = /count {
            content_by_lua_block {
                local count = 0
                $count
                for _, key in ipairs(data:get_keys(0)) do
                    if key:sub(1,#prefix) == prefix then count = count + 1 end
                end
                ngx.say(count)
            }
        }
        location = /plain { try_files /allowed =404; }
        location = /geo {
            if (\$blocked) { return 403; }
            try_files /allowed =404;
        }
        location = /guarded {
            access_by_lua_block {
                if ngx.shared.crowdsec_cache:get("startup") ~= false then
                    return ngx.exit(ngx.HTTP_SERVICE_UNAVAILABLE)
                end
                require("crowdsec").Allow(ngx.var.remote_addr)
            }
            try_files /allowed =404;
        }
        location = / {
            access_by_lua_block { require("crowdsec").Allow(ngx.var.remote_addr) }
            try_files /allowed =404;
        }
    }
}
NGINX);
        $this->launchNginx();
    }

    /** Start a disposable master using the test's own already-rendered nginx.conf. */
    public function launchNginx(): void
    {
        $root = self::NGINX;
        $dir = $this->dir;
        $port = $this->port;
        $lib = "$root/usr/lib/x86_64-linux-gnu";
        $pin = $this->cpus ? ['taskset', '-c', $this->cpus] : [];
        $this->nginx = new Process([...$pin, "$root/usr/sbin/nginx", '-p', "$dir/", '-c', "$dir/nginx.conf", '-e', 'stderr'], $dir, ['LD_LIBRARY_PATH' => $lib]);
        $this->nginx->setTimeout(null)->start();
        $this->waitFor($this->nginx, "http://127.0.0.1:$port/plain");
    }

    public function diagnostics(): string
    {
        $log = "$this->dir/nginx.log";
        $tail = is_file($log) ? file_get_contents($log, offset: max(0, filesize($log) - 1600)) : '';
        return $tail . substr($this->nginx?->getErrorOutput() ?? '', -800) . substr($this->api?->getOutput() ?? '', -1000);
    }

    public function stopNginx(): void
    {
        $this->nginx?->stop(10);
    }

    public function close(): void
    {
        $this->stopNginx();
        $this->stopApi();
        (new Filesystem())->deleteDirectory($this->dir);
    }
}
