<?php

declare(strict_types=1);

require __DIR__ . '/qualification.php';

function workerPids(CrowdSecLab $lab): string
{
    $master = trim(file_get_contents("$lab->dir/nginx.pid"));
    return trim(file_get_contents("/proc/$master/task/$master/children"));
}

[$nginx, $generator] = labCpuGroups();
$smoke = ($argv[1] ?? '') === '--smoke';
$seconds = $smoke ? 60 : 86400;
$size = CrowdSecLab::MAX_DECISIONS;
$lab = new CrowdSecLab(2, $nginx);
$process = null;
try {
    fixture($lab, $size, true);
    $t = hrtime(true);
    $lab->startNginx();
    $state = published($lab, $size);
    $cold = ms($t);
    evidence(['cold_ms' => $cold, 'health' => $state, 'smoke' => $smoke]);
    $writer = $lab->client(30 * 3600);
    checkLabContinuity();
    $process = traffic($lab, $generator, 'mixed', 'sample', 0, $seconds, 42, 1000, scheduled: true);
    $start = hrtime(true);
    $workers = workerPids($lab);
    $times = $reloads = $memory = [];
    $outages = 0;
    $active = true;
    $nextRestart = $smoke ? 15 : 3600;
    $nextOutage = $smoke ? 35 : 1800;
    while ($process->isRunning()) {
        checkLabContinuity();
        $elapsed = ms($start) / 1000;
        if (workerPids($lab) !== $workers) {
            throw new RuntimeException('Unexpected worker replacement.');
        }
        $state = health($lab);
        if ($state['rejections_total'] || $state['free_bytes'] < 0.1 * $state['decision_bytes'] || !$state['ready']) {
            throw new RuntimeException('Unhealthy policy ' . json_encode($state));
        }
        if ($elapsed >= $nextRestart) {
            $t = hrtime(true);
            $lab->reloadNginx();
            published($lab, $size - (int) !$active, $state['version']);
            // Old workers may still be draining when the writer publishes.
            do {
                $live = explode(' ', workerPids($lab));
                if (count($live) === $lab->workers && !array_intersect($live, explode(' ', $workers))) {
                    break;
                }
                if (ms($t) >= 10000) {
                    throw new RuntimeException('Worker generation did not stabilize.');
                }
                usleep(50000);
            } while (true);
            $reloads[] = ms($t);
            $workers = implode(' ', $live);
            $nextRestart += 3600;
        } elseif ($elapsed >= $nextOutage) {
            $lab->stopApi();
            sleep(3);
            $outage = health($lab);
            if ($outage['ready'] || $outage['error'] !== 'api' || $outage['version'] !== $state['version']) {
                throw new RuntimeException('Outage did not preserve the last good version.');
            }
            expectStatus($lab, '127.0.0.3', $active ? 403 : 200);
            $lab->startApi();
            published($lab, $size - (int) !$active, $state['version']);
            ++$outages;
            $nextOutage += 3600;
        } else {
            $t = hrtime(true);
            $active ? $writer->removeDeny('127.0.0.3') : $writer->addDeny('127.0.0.3');
            $active = !$active;
            waitStatus($lab, '127.0.0.3', $active ? 403 : 200);
            $times[] = ms($t);
            published($lab, $size - (int) !$active, $state['version']);
        }

        $stats = resources($lab->dir);
        $api = file_get_contents('/proc/' . $lab->apiPid() . '/smaps_rollup');
        preg_match('/^Pss:\s+(\d+)/m', $api, $match);
        $stats['api_pss_kib'] = (int) $match[1];
        $memory[] = $stats['pss_kib'] + $stats['api_pss_kib'];
        evidence(['elapsed_s' => $elapsed, 'stats' => $stats, 'health' => health($lab),
            'last_propagation_ms' => end($times), 'last_reload_ms' => end($reloads)]);
        sleep($smoke ? 1 : 10);
    }
    $traffic = collectTraffic($process);
    checkLabContinuity();
    $propagation = distribution($times);
    // Compare like-for-like windows after initial allocation and first recovery.
    $window = max(1, (int) floor(count($memory) / 8));
    $baseline = distribution(array_slice($memory, $window, $window))['p50'];
    $growth = distribution(array_slice($memory, -$window))['p50'] / $baseline - 1;
    $final = health($lab);
    countCache($lab, $size - (int) !$active);
    $valid = $final['ready'] && !$final['rejections_total'] && $cold < 10000 && $reloads
        && max($reloads) < 10000 && $propagation['p99'] < 2000 && $growth <= 0.1
        && $traffic['Requests'] === $seconds * 1000 && workerPids($lab) === $workers
        && count($reloads) >= ($smoke ? 1 : 23) && $outages >= ($smoke ? 1 : 24);
    evidence(compact('seconds', 'traffic', 'propagation', 'growth', 'reloads', 'outages', 'smoke')
        + ['thresholds_met' => $valid, 'qualified' => !$smoke && $valid]);
    $code = $smoke || $valid ? 0 : 1;
} finally {
    $process?->stop(2);
    $lab->close();
}
exit($code);
