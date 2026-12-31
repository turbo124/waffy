<?php

declare(strict_types=1);

function distribution(array $samples): array
{
    if (!$samples) {
        return [];
    }
    sort($samples, SORT_NUMERIC);
    $result = [];
    foreach ([50, 95, 99, 100] as $p) {
        $result['p'.$p] = round($samples[(int) ceil(count($samples) * $p / 100) - 1], 2);
    }
    return $result;
}

// Linux proportional memory counts shared pages once across these processes.
function resources(string $dir): array
{
    $master = trim(file_get_contents("$dir/nginx.pid"));
    $workers = trim(file_get_contents("/proc/$master/task/$master/children"));
    $pss = $private = $ticks = 0;
    foreach (explode(' ', "$master $workers") as $pid) {
        $stats = explode(' ', file_get_contents("/proc/$pid/stat"));
        $ticks += $stats[13] + $stats[14];
        $memory = file_get_contents("/proc/$pid/smaps_rollup");
        preg_match('/^Pss:\s+(\d+)/m', $memory, $m);
        $pss += (int) $m[1];
        preg_match_all('/^Private_(?:Clean|Dirty):\s+(\d+)/m', $memory, $m);
        $private += array_sum($m[1]);
    }
    return ['pss_kib' => $pss, 'private_kib' => $private, 'cpu_ticks' => $ticks];
}
