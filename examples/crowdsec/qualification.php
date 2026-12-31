<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/probes.php';

/** Linux uptime counts suspend time. PHP's monotonic clock pauses during suspend. */
function checkLabContinuity(): void
{
    static $baseline = null;
    $uptime = file_get_contents('/proc/uptime');
    if (!$uptime || (float) $uptime <= 0) {
        throw new RuntimeException('Cannot measure host suspend time.');
    }
    $difference = (float) $uptime - hrtime(true) / 1e9;
    $baseline ??= $difference;
    if ($difference - $baseline > 1.0) {
        throw new RuntimeException('Host suspended during qualification. Preserve this run and repeat on an awake host.');
    }
}

function labCpuGroups(bool $stock = false): array
{
    if ($stock && getenv('WAFFY_CROWDSEC_LUA_LIB') !== false && getenv('WAFFY_CROWDSEC_LUA_LIB') !== '') {
        throw new RuntimeException('Unset WAFFY_CROWDSEC_LUA_LIB for stock bouncer testing.');
    }
    if (!$stock && !getenv('WAFFY_CROWDSEC_LUA_LIB')) {
        throw new RuntimeException('Set WAFFY_CROWDSEC_LUA_LIB to the modified bouncer.');
    }
    preg_match('/Cpus_allowed_list:\s+([0-9,-]+)/', file_get_contents('/proc/self/status'), $match);
    $cores = [];
    foreach (explode(',', $match[1]) as $range) {
        $pair = explode('-', $range);
        foreach (range((int) $pair[0], (int) end($pair)) as $cpu) {
            $siblings = trim(file_get_contents("/sys/devices/system/cpu/cpu$cpu/topology/thread_siblings_list"));
            $cores[$siblings] ??= $cpu;
        }
    }
    if (count($cores) < 4) {
        throw new RuntimeException('Need four distinct physical cores for pinned Nginx and generator processes.');
    }

    return array_map(static fn ($group) => implode(',', $group), array_chunk(array_values($cores), 2));
}

function fixture(CrowdSecLab $lab, int $size, bool $soak = false): void
{
    $lab->setup();
    // Match response sizes for plain and filtered denials.
    file_put_contents("$lab->dir/bouncer.conf.local", "BAN_TEMPLATE_PATH=\n");
    $compile = new Process(['go', 'build', '-o', "$lab->dir/traffic", __DIR__ . '/traffic.go']);
    $compile->setTimeout(180)->mustRun();
    $file = fopen("$lab->dir/traffic.txt", 'wb');
    $client = $lab->client(30 * 3600);
    $batch = [];
    for ($i = 0; $i < max(1000, $size); ++$i) {
        $miss = $i % 2 ? long2ip(0xc6120000 + $i) : sprintf('2001:db8:fffe::%x:%x', $i >> 16, $i & 65535);
        if ($i >= $size) {
            fwrite($file, "$miss\n");
            continue;
        }
        // 90% hosts, 10% networks. Probe an interior address for each range.
        $v6 = sprintf('2001:db8:%x:%x', 1 + ($i >> 16), $i & 65535);
        $entry = match (true) {
            $soak && $i === 0 => '127.0.0.3',
            $i % 20 === 0 => long2ip(0x0a000000 + $i * 128) . '/25',
            $i % 20 === 1 => "$v6::/64",
            $i % 4 === 2 => "$v6::1",
            default => long2ip(0xac100000 + $i),
        };
        $hit = match (true) {
            str_ends_with($entry, '/25') => long2ip(0x0a000000 + $i * 128 + 73),
            str_ends_with($entry, '/64') => "$v6::ae",
            default => $entry,
        };
        // Reserve a slot for the changing sentinel during soak tests.
        fwrite($file, $soak && !$i ? "$miss\n" : "$miss $hit\n");
        $batch[] = $entry;
        if (count($batch) === 1000 || $i === $size - 1) {
            $client->addMany($batch);
            $batch = [];
        }
    }
    fclose($file);
}

function health(CrowdSecLab $lab): array
{
    return json_decode(probe($lab, path: 'status')[2], true, flags: JSON_THROW_ON_ERROR);
}

function published(CrowdSecLab $lab, int $size, string $previous = ''): array
{
    $start = hrtime(true);
    do {
        $state = health($lab);
        if ($state['ready'] && !$state['shadow'] && $state['active'] === $size && $previous !== $state['version']) {
            return $state;
        }
        usleep(50000);
    } while (ms($start) < 60000);
    throw new RuntimeException('Publication timeout ' . json_encode($state));
}

function traffic(CrowdSecLab $lab, string $cpus, string $mode, string $path, int $warmup, int $seconds,
    int $seed, int $rate = 0, bool $scheduled = false): Process
{
    $process = new Process(['taskset', '-c', $cpus, './traffic', (string) $lab->port,
        $mode, $path, $warmup, $seconds, $seed, $rate, ...($scheduled ? ['scheduled'] : [])], $lab->dir, ['GOMAXPROCS' => '2']);
    $process->setTimeout($warmup + $seconds + 15)->start();
    if (!$process->waitUntil(static fn ($type, $text) => str_contains($text, 'ready'))) {
        throw new RuntimeException($process->getErrorOutput());
    }

    return $process;
}

function readTraffic(Process $process): array
{
    if ($process->wait() !== 0) {
        throw new RuntimeException($process->getErrorOutput());
    }
    return json_decode(explode("\n", $process->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
}

function collectTraffic(Process $process): array
{
    $sample = readTraffic($process);
    if (!$sample['Requests'] || $sample['Errors'] || $sample['Missed'] || $sample['P99'] >= 100000) {
        throw new RuntimeException('Invalid traffic sample ' . json_encode($sample));
    }

    return $sample;
}

function evidence(array $record): void
{
    echo json_encode($record, JSON_THROW_ON_ERROR), "\n";
    flush();
}
