<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Turbo124\Waffy\CrowdSec;

require __DIR__ . '/probes.php';

// A single long-lived writer. Do not hide an overloaded queue by extending the
// admission window. Each individual add includes the allowlist preflight.
function writes(CrowdSecLab $lab, CrowdSec $client, int $rate, int $index): array
{
    $seconds = 3;
    $traffic = new Process([
        PHP_BINARY, __DIR__ . '/../njs/scale/traffic.php', (string) $lab->port,
        'guarded', 'mixed', '32', '1000', (string) $seconds,
    ]);
    $traffic->start();
    $traffic->waitUntil(static fn ($type, $out) => str_contains($out, 'ready'));
    $start = hrtime(true);
    $acks = [];
    $values = [];
    for ($i = 0; $i < $rate * $seconds; ++$i) {
        $due = $start + $i * 1e9 / $rate;
        usleep(max(0, (int) (($due - hrtime(true)) / 1000)));
        $ip = long2ip(0x7f200000 + $index * 65536 + $i);
        $before = hrtime(true);
        if ($before >= $start + $seconds * 1e9) {
            break;
        }
        $client->addDeny($ip);
        $acks[] = ms($before);
        $values[] = $ip;
    }
    $elapsed = ms($start);
    $lag = waitStatus($lab, end($values), 403);
    if ($traffic->wait() !== 0) {
        throw new RuntimeException($traffic->getErrorOutput());
    }
    $result = json_decode(explode("\n", $traffic->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
    $errors = 0;
    foreach ($values as $ip) {
        if (probe($lab, $ip, 'guarded')[0] !== 403) {
            ++$errors;
        }
    }

    return [
        'scheduled_per_s' => $rate, 'window_s' => $seconds,
        'submitted' => count($acks), 'not_submitted' => $rate * $seconds - count($acks),
        'observed_per_s' => round(count($acks) / max($seconds, $elapsed / 1000), 1),
        'submit_elapsed_ms' => $elapsed, 'ack_ms' => distribution($acks),
        'last_ip_wait_ms' => $lag, 'verification_errors' => $errors, 'traffic' => $result,
    ];
}

$lab = new CrowdSecLab();
$report = ['size' => 4096, 'workers' => 2];
try {
    $lab->setup();
    seed($lab, 4096);
    warm($lab);
    $client = $lab->client();
    $total = countCache($lab, 4096);
    // Warm the machine session so first-login cost is separate.
    $client->removeDeny('127.0.0.254');
    foreach ([1, 10, 100, 1000] as $index => $rate) {
        $row = writes($lab, $client, $rate, $index);
        $total += $row['submitted'];
        $row['cache'] = countCache($lab, $total);
        $report['writes'][] = $row;
        if ($row['verification_errors'] || $row['traffic']['errors'] || $row['traffic']['unsent']) {
            throw new RuntimeException('Incorrect verification or incomplete read traffic.');
        }
    }
    $client->clearDenyList();
    $clear = hrtime(true);
    $report['clear_first_ip_ms'] = waitStatus($lab, '::1', 200);
    // Deletes become visible individually. One allowed IP does not prove
    // that the stream worker has finished removing the rest of the batch.
    $report['remaining_at_first_allow'] = (int) probe($lab, path: 'count')[2];
    while (probe($lab, path: 'count')[2] !== '0' && ms($clear) < 15000) {
        usleep(25000);
    }
    $report['clear_all_ms'] = ms($clear);
    $report['final_cache'] = countCache($lab, 0);
    $report['ok'] = true;
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $lab->diagnostics() . "\n");
    throw $e;
} finally {
    $lab->close();
}
