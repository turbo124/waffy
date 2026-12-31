<?php

declare(strict_types=1);

// Loopback-only load generator, started by scale.php. One outstanding operation
// per handle. Paced runs include scheduling delay to expose publication stalls.
require __DIR__ . '/stats.php';
[, $port, $path, $mix, $clients, $rate, $duration] = $argv;
$multi = curl_multi_init();
$handles = $available = $expected = [];
for ($i = 0; $i < $clients; ++$i) {
    $hit = $mix === 'hit' || ($mix === 'mixed' && $i % 2);
    $host = $hit ? '[::1]' : '127.0.0.1';
    $handle = curl_init("http://$host:" . (int) $port . "/$path");
    curl_setopt_array($handle, [
        CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 5000,
    ]);
    $expected[$i] = $hit ? 403 : 200;
    $handles[$i] = $handle;
    $available[] = $i;
}

$errors = $requests = 0;
$times = $started = [];
$start = isset($argv[7]) ? (int) $argv[7] : hrtime(true);
if (isset($argv[7])) {
    if ($start < hrtime(true)) {
        throw new RuntimeException('Missed synchronized start');
    }
    usleep(max(0, (int) (($start - hrtime(true)) / 1000)));
}
$end = $start + (float) $duration * 1e9;
$next = $start;
echo "ready\n";
do {
    $now = hrtime(true);
    while ($available && $now >= $next && $now < $end) {
        $id = array_shift($available);
        $started[$id] = $rate ? $next : $now;
        curl_multi_add_handle($multi, $handles[$id]);
        ++$requests;
        if ($rate) {
            $next = $start + $requests * 1e9 / $rate;
        }
    }
    if (curl_multi_exec($multi, $running) !== CURLM_OK) {
        throw new RuntimeException('curl_multi failed');
    }
    while ($done = curl_multi_info_read($multi)) {
        $handle = $done['handle'];
        $id = array_search($handle, $handles, true);
        $times[] = (hrtime(true) - $started[$id]) / 1e3;
        if ($done['result'] !== CURLE_OK || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== $expected[$id]) {
            ++$errors;
        }
        curl_multi_remove_handle($multi, $handle);
        $available[] = $id;
    }
    $now = hrtime(true);
    if ($running > 0 && (!$available || $now >= $end || $next > $now)) {
        curl_multi_select($multi, $available && $now < $end ? ($next - $now) / 1e9 : 0.02);
    } elseif (!$running && $next > $now) {
        usleep((int) (($next - $now) / 1000));
    }
} while ($now < $end || $running);
echo json_encode([
    'requests' => $requests, 'rps' => round($requests * 1e9 / ($now - $start)),
    'errors' => $errors, 'unsent' => max(0, (int) round($rate * $duration) - $requests),
    'latency_us' => distribution($times),
], JSON_THROW_ON_ERROR);
