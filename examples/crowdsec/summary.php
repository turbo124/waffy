<?php

declare(strict_types=1);

// Only combine like workloads. A percentile of generator summaries is not
// the percentile of all requests. Keep per-generator latencies in raw reports.
if ($argc < 2) {
    fwrite(STDERR, "Supply one or more SIZE-WORKERS.json files.\n");
    exit(1);
}
echo "mode entries workers plain_rps geo_rps crowdsec_rps loss_pct seed_s ready_s restart_s nginx_MiB api_MiB mixed_p99_us(0,1,10,100,1000)\n";
foreach (array_slice($argv, 1) as $file) {
    $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    if (!$data['ok']) {
        fwrite(STDERR, sprintf("Failed profile %s. %s\n", $file, $data['failure']));
        $failed = true;
        continue;
    }
    $incremental = $data['incremental'] ?? false;
    $expected = $data['size'] + (($data['write_mode'] ?? 'add') === 'renew' ? 0 : 3333);
    if ($data['cache'] !== $data['size'] || count($data['rounds']) !== 3
        || $data['mixed'][4]['cache'] !== $expected || (!$incremental && $data['restart_cache'] !== $expected)) {
        throw new RuntimeException("Incomplete data in $file.");
    }
    $median = [];
    foreach (['plain', 'geo', 'crowdsec'] as $route) {
        $samples = array_column($data['rounds'], $route);
        if (count($samples) !== 3 || array_sum(array_column($samples, 'errors')) !== 0) {
            throw new RuntimeException("Incomplete route in $file.");
        }
        $rps = array_column($samples, 'rps');
        sort($rps);
        $median[$route] = $rps[1];
    }
    $p99 = [];
    foreach ($data['mixed'] as $sample) {
        if ($sample['requests'] !== 3000 || $sample['errors'] || $sample['unsent']) {
            throw new RuntimeException("Incomplete paced sample in $file.");
        }
        $p99[$sample['batch_size']] = round($sample['latency_us']['p99']);
    }
    if (array_keys($p99) !== [0, 1, 10, 100, 1000]) {
        throw new RuntimeException("Missing update profile in $file.");
    }
    printf("%s %d %d %d %d %d %.1f %.2f %s %s %.1f %.1f %s\n",
        $incremental ? 'incremental' : 'cold',
        $data['size'], $data['workers'], $median['plain'], $median['geo'], $median['crowdsec'],
        100 * (1 - $median['crowdsec'] / $median['plain']), $data['seed_ms'] / 1000,
        $incremental ? '-' : sprintf('%.2f', $data['startup']['ready_ms'] / 1000),
        $incremental ? '-' : sprintf('%.2f', ($data['restart_api_ms'] + $data['restart']['ready_ms']) / 1000),
        $data['nginx']['pss_kib'] / 1024, $data['api_pss_kib'] / 1024, implode(',', $p99));
}
exit(isset($failed) ? 1 : 0);
