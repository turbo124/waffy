<?php

declare(strict_types=1);

require __DIR__ . '/qualification.php';

[$nginx, $client] = labCpuGroups();
checkLabContinuity();
$smoke = ($argv[1] ?? '') === '--smoke';
[$rounds, $warmup, $seconds] = $smoke ? [2, 1, 1] : [7, 10, 30];
evidence(compact('nginx', 'client', 'smoke', 'rounds', 'warmup', 'seconds') + ['latency' => 'us']);
$valid = true;
foreach ($smoke ? [0, 1000] : [0, 1000, 5000, 10000, 20000, 50000, 100000] as $size) {
    $lab = new CrowdSecLab(2, $nginx);
    try {
        fixture($lab, $size);
        $start = hrtime(true);
        $lab->startNginx();
        $state = published($lab, $size);
        $cold = ms($start);
        evidence(['size' => $size, 'cold_ms' => $cold, 'state' => $state]);
        $valid = $valid && $cold < 10000;
        foreach ($size ? ['allow', 'block', 'mixed'] : ['allow'] as $mode) {
            $samples = [];
            for ($round = 1; $round <= $rounds; ++$round) {
                foreach ($round % 2 ? ['plain', 'sample'] : ['sample', 'plain'] as $path) {
                    $process = traffic($lab, $client, $mode, $path, $warmup, $seconds, $round);
                    sleep($warmup);
                    $before = resources($lab->dir);
                    $sample = collectTraffic($process);
                    checkLabContinuity();
                    $after = resources($lab->dir);
                    $sample['cpu_ticks_per_1k'] = 1000 * ($after['cpu_ticks'] - $before['cpu_ticks']) / $sample['Requests'];
                    $samples[$path][] = $sample;
                    evidence(compact('size', 'mode', 'round', 'path', 'sample', 'after'));
                }
            }
            $cv = [];
            foreach ($samples as $route => $runs) {
                $rates = array_column($runs, 'Rate');
                $mean = array_sum($rates) / $rounds;
                $cv[$route] = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $rates)) / ($rounds - 1)) / $mean;
            }
            $extra = array_map(static fn ($a, $b) => $a['P99'] - $b['P99'], $samples['sample'], $samples['plain']);
            $valid = $valid && max($cv) <= 0.05 && max($extra) < 1000;
            evidence(compact('size', 'mode', 'cv', 'extra'));
        }
        $last = health($lab);
        if (!$last['ready'] || $last['version'] !== $state['version'] || $last['failures_total']) {
            throw new RuntimeException('Policy changed during timed traffic.');
        }
    } finally {
        $lab->close();
    }
}
evidence(['qualified' => !$smoke && $valid, 'thresholds_met' => $valid, 'smoke' => $smoke]);
exit($valid || $smoke ? 0 : 1);
