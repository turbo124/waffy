<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\Njs;
use WaffyLab\Lab;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/Lab.php';
require __DIR__.'/scale/stats.php';
require __DIR__.'/scale/parallel.php';

function fixture(int $size): array
{
    $hosts = ['::1', '127.0.0.3', '198.51.100.0/24', '2001:db8:ffff::/53'];
    for ($i = count($hosts); $i < $size; ++$i) {
        $hosts[] = $i % 4 === 0
            ? sprintf('2001:db8:1::%x:%x', $i >> 16, $i & 65535)
            : long2ip(0x0a000000 + $i);
    }
    return $hosts;
}

function localRequest(CurlHandle $handle, int $expected): int
{
    $response = curl_exec($handle);
    if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== $expected ||
        !preg_match('/X-Worker: (\d+)/i', (string) $response, $match)) {
        throw new RuntimeException("Expected $expected: " . curl_error($handle) . " $response");
    }

    return (int) $match[1];
}

function peer(int $port, string $source): CurlHandle
{
    $curl = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($curl, [
        CURLOPT_INTERFACE => $source, CURLOPT_PROXY => '', CURLOPT_HEADER => true,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
    ]);

    return $curl;
}

// Exercise random and boundary values against a separate implementation, using
// actual local client addresses and an isolated lab. Never change system Nginx.
function checkMatching(Lab $lab): int
{
    mt_srand(124);
    $networks = ['127.1.1.0/31', '127.1.1.0', '127.2.0.0/17', '127.3.64.0/18', '::1/127'];
    $lab->client->replaceDenyList($networks);
    $lab->client->removeDeny('127.1.1.0');
    unset($networks[1]);
    $samples = ['127.1.1.0', '127.1.1.1', '127.1.1.2', '127.2.127.255', '127.2.128.0'];
    for ($i = 0; $i < 64; ++$i) {
        $samples[] = long2ip(0x7f020000 + mt_rand(0, 131071));
    }
    foreach ($samples as $ip) {
        localRequest(peer($lab->port, $ip), IpUtils::checkIp($ip, $networks) ? 403 : 200);
    }

    return count($samples);
}

function exercise(Lab $lab, array $peers, string $case, int $seconds): array
{
    [$path, $mix, $clients, $rate, $writes] = explode(':', $case);
    $process = new Process([PHP_BINARY, __DIR__.'/scale/traffic.php', (string) $lab->port, $path, $mix, $clients, $rate, (string) $seconds]);
    $process->setTimeout($seconds + 15);
    $before = resources($lab->dir);
    $process->start();
    $process->waitUntil(static fn ($type, $out) => str_contains($out, 'ready'));
    $start = hrtime(true);
    $maxPss = $before['pss_kib'];
    $activation = $ack = [];
    $busy = 0;
    $count = (int) $writes * $seconds;
    for ($i = 0; $i < $count; ++$i) {
        $due = $start + ($i + 0.25) * 1e9 / (int) $writes;
        usleep(max(0, (int) (($due - hrtime(true)) / 1000)));
        $t = hrtime(true);
        $remove = $i % 3 === 0;
        try {
            if ($remove) {
                $lab->client->removeDeny('127.0.0.3');
            } else {
                $lab->client->addDeny('127.0.0.3', $i % 3 === 1 ? 60 : null);
            }
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }
            ++$busy;
            continue;
        }
        $ack[] = (hrtime(true) - $t) / 1e6;
        foreach ($peers as $pid => $peer) {
            if (localRequest($peer, $remove ? 200 : 403) !== $pid) {
                throw new RuntimeException('Worker changed during activation measurement');
            }
        }
        $activation[] = (hrtime(true) - $t) / 1e6;
        $maxPss = max($maxPss, resources($lab->dir)['pss_kib']);
    }
    if ($process->wait() !== 0) {
        throw new RuntimeException($process->getErrorOutput());
    }
    $after = resources($lab->dir);
    $traffic = json_decode(explode("\n", $process->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
    if ($traffic['errors'] || $traffic['requests'] === 0) {
        throw new RuntimeException('Incorrect stable decision or transport error: '.json_encode($traffic));
    }
    if ($count) {
        $lab->client->addDeny('127.0.0.3');
    }

    return $traffic + [
        'writes' => $count, 'busy' => $busy, 'ack_ms' => distribution($ack),
        'activation_ms' => distribution($activation), 'sampled_pss_kib' => max($maxPss, $after['pss_kib']),
        'private_kib' => $after['private_kib'], 'nginx_ticks' => $after['cpu_ticks'] - $before['cpu_ticks'],
    ];
}

$options = getopt('', ['size:', 'runs:', 'seconds:', 'quick', 'restart', 'parallel', 'volatile', 'native']);
$size = (int) ($options['size'] ?? 4096);
$runs = (int) ($options['runs'] ?? 3);
$seconds = (int) ($options['seconds'] ?? 2);
if ($size < 1000 || $size > 1000000 || $runs < 1 || $seconds < 1) {
    throw new InvalidArgumentException('Use --size=1000..1000000 --runs=1 or more --seconds=1 or more');
}
$native = isset($options['native']);
$compare = $native && isset($options['parallel']);
if (($native || isset($options['volatile'])) && isset($options['restart'])) {
    throw new InvalidArgumentException('Restart recovery requires persistent dictionaries.');
}
$lab = new Lab($size, isset($options['volatile']), $native);
try {
    $entries = fixture($size);
    $geo = fopen($lab->dir.'/benchmark.geo', 'w');
    foreach ($entries as $entry) {
        fwrite($geo, "$entry 1;\n");
    }
    fclose($geo);
    $t = hrtime(true);
    $lab->start(benchmark: true, compare: $compare);
    $startMs = (hrtime(true) - $t) / 1e6;
    $empty = resources($lab->dir);
    $checks = checkMatching($lab);
    $t = hrtime(true);
    $lab->client->replaceDenyList($entries);
    $loadMs = (hrtime(true) - $t) / 1e6;
    usleep(20000);
    $status = $lab->client->status();
    if ($status['count'] !== $size) {
        throw new RuntimeException('Unexpected published count');
    }
    if ($size === $status['limit']) {
        try {
            $lab->client->addDeny('192.0.2.5');
            throw new RuntimeException('Capacity overrun');
        } catch (RuntimeException $e) {
            usleep(20000);
            if ($e->getCode() !== 507 || $status['revision'] !== $lab->client->status()['revision']) {
                throw $e;
            }
        }
    }
    $driver = $native ? 'native' : 'njs';
    $engine = $native
        ? hash_file('sha256', getenv('WAFFY_NATIVE_MODULE') ?: __DIR__.'/../../native/.build/ngx_http_waffy_module.so')
        : hash_file('sha256', $lab->dir.'/waffy.js');
    if ($compare) {
        $njs = new Njs($lab->dir.'/njs.sock');
        $njs->replaceDenyList($entries);
        if ($njs->status()['count'] !== $size) {
            throw new RuntimeException('Unexpected njs count');
        }
        // Ensure a missing handler cannot look like a fast implementation.
        foreach (['plain', 'geo', 'njs', ''] as $route) {
            foreach (['127.0.0.1', '[::1]'] as $host) {
                $curl = curl_init("http://$host:{$lab->port}/$route");
                curl_setopt_array($curl, [
                    CURLOPT_PROXY => '', CURLOPT_HEADER => true,
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
                ]);
                localRequest($curl, $route !== 'plain' && $host === '[::1]' ? 403 : 200);
            }
        }
    }
    if (isset($options['parallel'])) {
        echo json_encode([
            'size' => $size, 'seconds' => $seconds, 'generators' => 4, 'clients' => 32,
            'driver' => $driver, 'engine' => $engine, 'workers' => 2, 'reference_checks' => $checks,
            'runs' => compareReaders($lab, $runs, $seconds),
        ], JSON_THROW_ON_ERROR)."\n";
        return;
    }

    $peers = [];
    for ($i = 0; count($peers) < 2 && $i < 100; ++$i) {
        $peer = peer($lab->port, '127.0.0.3');
        $peers[localRequest($peer, 403)] = $peer;
        usleep(1000);
    }
    if (count($peers) !== 2) {
        throw new RuntimeException('Could not pin a connection to each worker');
    }
    $cases = ['plain:miss:32:0:0', 'geo:miss:32:0:0', ':miss:32:0:0',
        'plain:miss:32:1000:0', ':miss:32:1000:10', ':mixed:32:1000:10'];
    if (!isset($options['quick'])) {
        array_push($cases, 'plain:miss:1:0:0', 'geo:miss:1:0:0', ':miss:1:0:0',
            ':hit:32:0:0', 'geo:mixed:32:0:0', ':mixed:32:0:0', ':mixed:32:1000:1', ':miss:1:1000:10');
    }
    $report = [
        'size' => $size, 'persistence' => !$native && !isset($options['volatile']), 'workers' => 2, 'seconds' => $seconds, 'seed' => 124,
        'php' => PHP_VERSION, 'driver' => $driver, 'engine' => $engine,
        'index' => $native ? null : hash_file('sha256', $lab->dir.'/table.js'), 'empty' => $empty,
        'cold_ms' => round($startMs, 2), 'reference_checks' => $checks, 'snapshot_ms' => round($loadMs, 2),
        'php_peak_bytes' => memory_get_peak_usage(true), 'status' => $status, 'memory' => resources($lab->dir),
    ];
    for ($i = 0; $i < $runs; ++$i) {
        foreach ($cases as $case) {
            $name = str_starts_with($case, ':') ? $driver.$case : $case;
            $result = exercise($lab, $peers, $case, $seconds);
            $report['runs'][$i][$name] = $result;
            fprintf(STDERR, "%d %d %s %d rps p99 %.0f us\n", $size, $i+1, $name, $result['rps'], $result['latency_us']['p99']);
        }
    }
    if (isset($options['restart'])) {
        unset($peers, $peer);
        $t = hrtime(true);
        $lab->stop();
        $lab->start(benchmark: true, compare: $compare);
        $report['restart_ms'] = round((hrtime(true) - $t) / 1e6, 2);
        if ($lab->client->status()['count'] !== $size) {
            throw new RuntimeException('List lost on restart');
        }
        localRequest(peer($lab->port, '127.0.0.3'), 403);
    }
    $lab->client->clearDenyList();
    usleep(20000);
    $t = hrtime(true);
    $lab->client->addMany(array_slice($entries, 0, 1000), 1);
    $report['batch_1000_ms'] = round((hrtime(true) - $t) / 1e6, 2);
    usleep(1100000);
    if ($lab->client->status()['count'] !== 0) {
        throw new RuntimeException('Expired entries were retained');
    }
    $t = hrtime(true);
    $lab->client->clearDenyList();
    $report['recycle_ms'] = round((hrtime(true) - $t) / 1e6, 2);
    echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
} finally {
    $lab->close();
}
