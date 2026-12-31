<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/probes.php';

function paced(CrowdSecLab $lab, int $rate, int $seconds, bool $renew): array
{
    $client = $lab->client();
    $process = new Process([
        PHP_BINARY, __DIR__ . '/../njs/scale/traffic.php', (string) $lab->port,
        '', 'mixed', '32', '1000', (string) $seconds,
    ]);
    $process->start();
    $process->waitUntil(static fn ($type, $out) => str_contains($out, 'ready'));
    $start = hrtime(true);
    $ack = [];
    for ($i = 0; $i < $seconds && $rate; ++$i) {
        usleep(max(0, (int) (($start + $i * 1e9 - hrtime(true)) / 1000)));
        $batch = [];
        for ($j = 0; $j < $rate; ++$j) {
            // At capacity, renew distinct pre-seeded IPv4 hosts (indices
            // divisible by four are IPv6). Keep the same write workload.
            $batch[] = $renew
                ? long2ip(0x0a000005 + 4 * ($i * $rate + $j))
                : long2ip(0x7f100000 + strlen((string) $rate) * 65536 + $i * $rate + $j);
        }
        $before = hrtime(true);
        $client->addMany($batch);
        $ack[] = ms($before);
    }
    $submitted = ms($start);
    $wait = $rate && !$renew ? waitStatus($lab, end($batch), 403) : null;
    if ($process->wait() !== 0) {
        throw new RuntimeException($process->getErrorOutput());
    }
    $result = json_decode(explode("\n", $process->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);

    return $result + ['batch_size' => $rate, 'batch_ack_ms' => $ack, 'submit_elapsed_ms' => $submitted, 'last_ip_wait_ms' => $wait];
}

$size = (int) ($argv[1] ?? 4096);
$workers = (int) ($argv[2] ?? 2);
if (!in_array($size, [4096, 10000, 20000, 60000, 96667, CrowdSecLab::MAX_DECISIONS], true) || !in_array($workers, [2, 8, 16], true)) {
    throw new InvalidArgumentException('Expected 4096, 10000, 20000, 60000, 96667 or 100000 decisions and 2, 8 or 16 workers.');
}
$incremental = ($argv[3] ?? '') === '--incremental';
$lab = new CrowdSecLab($workers);
$report = ['size' => $size, 'workers' => $workers, 'seconds' => 2, 'runs' => 3, 'clients' => 32, 'poll_s' => 1];
try {
    $lab->setup();
    $t = hrtime(true);
    seed($lab, $size, $incremental);
    $report['seed_ms'] = ms($t);
    if ($incremental) {
        $report['incremental'] = true;
    } else {
        $report['startup'] = warm($lab);
    }
    foreach (['', 'geo'] as $path) {
        expectStatus($lab, '127.0.0.3', 403, $path);
        expectStatus($lab, '::1', 403, $path);
        expectStatus($lab, '127.0.0.1', 200, $path);
    }
    $report['cache'] = countCache($lab, $size);
    $report['nginx'] = resources($lab->dir);
    preg_match('/^Pss:\s+(\d+)/m', file_get_contents('/proc/' . $lab->apiPid() . '/smaps_rollup'), $pss);
    $report['api_pss_kib'] = (int) $pss[1];
    $report['db_bytes'] = array_sum(array_map('filesize', glob("$lab->dir/data/crowdsec.db*")));
    fprintf(STDERR, "%d decisions verified in cache\n", $size);
    $report['rounds'] = compareRoutes($lab->dir, $lab->port, ['plain', 'geo', ''], 'crowdsec', 3, 2);
    $total = $size;
    $renew = $size === CrowdSecLab::MAX_DECISIONS;
    $report['write_mode'] = $renew ? 'renew' : 'add';
    foreach ([0, 1, 10, 100, 1000] as $rate) {
        $row = paced($lab, $rate, 3, $renew);
        $total += $renew ? 0 : $rate * 3;
        $row['cache'] = countCache($lab, $total);
        $report['mixed'][] = $row;
        if ($row['errors'] || $row['unsent']) {
            throw new RuntimeException('Invalid mixed traffic sample.');
        }
    }
    if (!$incremental) {
        $lab->stopNginx();
        $lab->stopApi();
        $t = hrtime(true);
        $lab->startApi();
        $report['restart_api_ms'] = ms($t);
        $report['restart'] = warm($lab);
        $report['restart_cache'] = countCache($lab, $total);
    }
    $report['ok'] = true;
} catch (Throwable $e) {
    $report['ok'] = false;
    $report['failure'] = $e->getMessage();
    fwrite(STDERR, $lab->diagnostics() . "\n" . $e . "\n");
} finally {
    $lab->close();
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
exit($report['ok'] ? 0 : 1);
