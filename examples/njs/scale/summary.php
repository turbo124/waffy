<?php

declare(strict_types=1);

// Summarize the raw JSON reports. Never combine percentiles as if their
// underlying request samples had been pooled.
function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

$files = array_slice($argv, 1) ?: glob(__DIR__.'/../../../docs/benchmarks/*.json');
$cases = [];
foreach ($files as $file) {
    $sample = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    if (isset($sample['generators'])) {
        foreach (array_keys($sample['runs'][0]) as $route) {
            $rps = array_column(array_column($sample['runs'], $route), 'rps');
            printf("%s %s median %d req/s\n", basename($file), $route, round(median($rps)));
        }
        continue;
    }
    $cases[pathinfo($file, PATHINFO_FILENAME)] = $sample;
}
uksort($cases, 'strnatcmp');
echo "Median of per-run values except for worst activation and total unsent/busy requests.\n";
printf("%-22s %9s %9s %9s %9s %9s %8s %8s %6s\n", 'Run', 'Load ms', 'ACK ms', 'p99 ms', 'Mix p99', 'Worst ms', 'Zone MiB', 'Unsent', 'Busy');
foreach ($cases as $name => $case) {
    $driver = $case['driver'] ?? 'njs';
    $reads = array_column($case['runs'], $driver.':miss:32:1000:10');
    $mixed = array_column($case['runs'], $driver.':mixed:32:1000:10');
    $all = array_merge($reads, $mixed);
    printf("%-22s %9.1f %9.2f %9.2f %9.2f %9.2f %8.1f %8d %6d\n",
        $name, $case['snapshot_ms'],
        median(array_column(array_column($reads, 'ack_ms'), 'p50')),
        median(array_column(array_column($reads, 'latency_us'), 'p99')) / 1000,
        median(array_column(array_column($mixed, 'latency_us'), 'p99')) / 1000,
        max(array_column(array_column($all, 'activation_ms'), 'p100')),
        ($case['status']['capacity'] - $case['status']['freePagesBytes']) / 1048576,
        array_sum(array_column($all, 'unsent')), array_sum(array_column($all, 'busy'))
    );
}
