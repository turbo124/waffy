<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Turbo124\Waffy\NativePolicy;
use WaffyLab\Lab;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../njs/Lab.php';

$size = (int) (getopt('', ['size:'])['size'] ?? 4096);
if ($size < 4 || $size > 1_000_000) {
    throw new InvalidArgumentException('Use --size=4..1000000');
}

function elapsed(int $since): float
{
    return round((hrtime(true) - $since) / 1e6, 2);
}

$lab = new Lab(limit: $size, native: true);
$watcher = null;
try {
    $path = $lab->dir.'/policy.sqlite';
    $policy = NativePolicy::initialize($path, $size);
    $lab->policy = $policy->status()['policy'];
    $entries = ['127.0.0.1', '198.51.100.0/24', '2001:db8:ffff::/53'];
    for ($i = 4; $i < $size; ++$i) {
        $entries[] = $i % 4 === 0
            ? sprintf('2001:db8:1::%x:%x', $i >> 16, $i & 65535)
            : long2ip(0x0a000000 + $i);
    }
    $start = hrtime(true);
    $policy->replaceDenyList($entries, 'initial');
    unset($entries);
    $receipt = $policy->blockMany(['::1'], 'temporary', 3600);
    $accepted = elapsed($start);
    $lab->start();
    $start = hrtime(true);
    $policy->reconcile($lab->client);
    $initial = elapsed($start);
    $start = hrtime(true);
    $policy->blockMany(['::1'], 'renew', 3600);
    $previous = $policy->reconcile($lab->client);
    $edit = elapsed($start);
    $lab->stop();

    $start = hrtime(true);
    $lab->start();
    if ($lab->client->status()['ready']) {
        throw new RuntimeException('Unexpected readiness before initial restore');
    }
    $watcher = new Process([PHP_BINARY, __DIR__.'/../../bin/waffy-policy', 'watch', $path, $lab->dir.'/waffy.sock']);
    $watcher->setTimeout(null);
    $watcher->start();
    $probes = 0;
    $handle = curl_init("http://127.0.0.1:{$lab->port}/");
    curl_setopt_array($handle, [CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 3, CURLOPT_RETURNTRANSFER => true]);
    do {
        curl_exec($handle);
        $code = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($code === 403) {
            break;
        }
        if ($code !== 503 || !$watcher->isRunning() || elapsed($start) > 120000) {
            throw new RuntimeException("Unexpected response $code during recovery. ".$watcher->getErrorOutput());
        }
        ++$probes;
        usleep(10000);
    } while (true);
    $restored = elapsed($start);
    $status = $lab->client->status();
    if ($status['count'] !== $size || $status['token'] !== $previous['token'] || $status['expiring'] !== 1
        || $status['revision'] !== $previous['revision'] || !$status['ready']) {
        throw new RuntimeException('Restored revision did not match');
    }
    clearstatcache();
    echo json_encode([
        'entries' => $size, 'workers' => 2, 'php' => PHP_VERSION, 'accept_ms' => $accepted,
        'initial_sync_ms' => $initial, 'renew_and_sync_ms' => $edit,
        'cold_to_first_403_ms' => $restored, 'gated_503_probes' => $probes,
        'revision' => $status['revision'], 'database_bytes' => filesize($path),
        'php_peak_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $watcher?->stop();
    $lab->close();
}
