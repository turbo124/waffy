<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/qualification.php';

// Always start with the pinned upstream bouncer. Only the comparison opts into the fork.
[$nginx, $generator] = labCpuGroups(stock: true);
$hash = hash_file('sha256', __DIR__ . '/.runtime/bouncer.tgz');
if ($hash !== '17ea1e5a4805dd292263dd62a07409a9dfcbd4e9a4b62beca2c15abcda7227ae') {
    throw new RuntimeException('Run examples/crowdsec/fetch for the pinned bouncer.');
}

function stockStart(CrowdSecLab $lab, string $profile): void
{
    $lab->setup();
    $cache = $profile === 'previous' ? 512 : 50;
    if ($profile !== 'previous') {
        if (!copy(__DIR__ . '/stock-10000/crowdsec-nginx-bouncer.conf.local', "$lab->dir/bouncer.conf.local")) {
            throw new RuntimeException('Missing stock profile.');
        }
    }
    (new Process(['go', 'build', '-o', "$lab->dir/traffic", __DIR__ . '/traffic.go']))->setTimeout(180)->mustRun();
    $writer = $lab->client();
    $start = hrtime(true);
    $pairs = $batch = [];
    for ($i = 0; $i < 10000; ++$i) {
        $v6 = $i % 4 === 0;
        $allow = $v6 ? sprintf('2001:db8:2::%x', $i + 1) : long2ip(0xc6120000 + $i);
        $deny = match ($i) {
            0 => '::1',
            1 => '127.0.0.3',
            default => $v6 ? sprintf('2001:db8:1::%x', $i + 1) : long2ip(0xac100000 + $i),
        };
        $pairs[] = "$allow $deny\n";
        $batch[] = $deny;
        if (count($batch) === 1000) {
            $writer->addMany($batch);
            $batch = [];
        }
    }
    $seed = ms($start);
    file_put_contents("$lab->dir/traffic.txt", implode('', $pairs));
    $start = hrtime(true);
    // The fork also reserves 1 MiB for control, 2 for metrics and 4 for CAPTCHA.
    $lab->startNginx($cache, decisionCacheMiB: $cache - 7);
    $cold = probe($lab, '::1')[0];
    while (probe($lab, path: 'ready')[2] !== 'ready') {
        if (ms($start) > 30000) {
            throw new RuntimeException('No complete initial stream.');
        }
        usleep(20000);
    }
    $ready = ms($start);
    countCache($lab, 10000);
    expectStatus($lab, '::1', 403);
    expectStatus($lab, '127.0.0.3', 403);
    expectStatus($lab, '127.0.0.1', 200);
    // Exercise every address at least once before timing randomized traffic.
    $curl = curl_init("http://127.0.0.1:$lab->port/sample");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 5]);
    foreach ($pairs as $pair) {
        [$allow, $deny] = explode(' ', trim($pair));
        foreach ([200 => $allow, 403 => $deny] as $expected => $ip) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, ["X-Lab-Ip: $ip"]);
            $body = curl_exec($curl);
            if ($body === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== $expected) {
                throw new RuntimeException("Unexpected $profile decision for $ip, expected $expected.");
            }
        }
    }
    evidence(compact('profile') + ['seed_ms' => $seed, 'ready_ms' => $ready, 'cold_http' => $cold,
        'verified_allows' => 10000, 'verified_blocks' => 10000, 'deny_body_bytes' => strlen($body),
        'cache_mib' => $cache, 'free_bytes' => (int) probe($lab, path: 'cache-free')[2],
        'nginx' => resources($lab->dir)]);
}

function stockSample(string $profile, CrowdSecLab $lab, string $mode, int $round, int $rate, int $duration,
    int $warm, string $cpus, bool $churn = false, string $family = 'both'): void
{
    $path = $profile === 'plain' ? 'plain' : 'sample';
    $process = traffic($lab, $cpus, $mode, $path, $warm, $duration, $round, $rate, scheduled: true);
    sleep($warm);
    $before = resources($lab->dir);
    $changes = [];
    if ($churn) {
        $writer = $lab->client();
        for ($i = 0; $i < 16; ++$i) {
            if (!$process->isRunning()) {
                throw new RuntimeException('Timed traffic finished before the policy changes.');
            }
            $block = $i % 2 === 1;
            $start = hrtime(true);
            $block ? $writer->addDeny('127.0.0.3') : $writer->removeDeny('127.0.0.3');
            $ack = ms($start);
            waitStatus($lab, '127.0.0.3', $block ? 403 : 200, 5);
            $changes[] = ['block' => $block, 'ack_ms' => $ack, 'total_ms' => ms($start)];
            usleep(25000 * ($i % 9));
        }
    }
    $sample = readTraffic($process);
    if (!$sample['Requests'] || $sample['Errors']) {
        throw new RuntimeException('Invalid sample ' . json_encode($sample));
    }
    if ($rate && $sample['Requests'] + $sample['Missed'] !== $duration * $rate) {
        throw new RuntimeException('Incomplete fixed-rate run.');
    }
    $after = resources($lab->dir);
    $cpu = round(($after['cpu_ticks'] - $before['cpu_ticks']) * 1000 / $sample['Requests'], 3);
    evidence(compact('profile', 'mode', 'family', 'round', 'rate', 'duration', 'warm', 'sample', 'changes') + [
        'ticks_per_1k' => $cpu, 'nginx_pss_kib' => $after['pss_kib'],
    ]);
}

function stockVerify(CrowdSecLab $lab, string $profile): void
{
    countCache($lab, 10000);
    expectStatus($lab, '127.0.0.3', 403);
    expectStatus($lab, '::1', 403);
    expectStatus($lab, '127.0.0.1', 200);
    if (preg_match('/cache\\) is full|failed to set key|failed to query the stream|no memory|exited on signal/i',
        file_get_contents("$lab->dir/nginx.log"))) {
        throw new RuntimeException("Cache, stream or worker failure in $profile.");
    }
    evidence(['profile' => $profile, 'final_count' => 10000, 'free_bytes' => (int) probe($lab, path: 'cache-free')[2]]);
}
