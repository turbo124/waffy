<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/hosts-10000.php';

$archive = $argv[1] ?? __DIR__ . '/../../../lua-cs-bouncer/dist/waffy-bouncer-1.0.0-rc.1.tar.gz';
$forkHash = '5589b3db0a951b4f908ac39b022da16cede82c6ee8ded1e59a6b9aced67438f9';
if (!is_file($archive) || hash_file('sha256', $archive) !== $forkHash) {
    throw new RuntimeException('Pass the pinned Waffy bouncer 1.0.0-rc.1 tar.gz as the first argument.');
}
$repeat = $argv[2] ?? null;
if (!in_array($repeat, [null, '1000', '2500', '5000'], true)) {
    throw new InvalidArgumentException('Optional second argument is the fixed rate to repeat (1000, 2500 or 5000).');
}
evidence(compact('nginx', 'generator', 'hash', 'forkHash') + [
    'stock' => '1.2.6', 'fork' => '1.0.0-rc.1', 'engine' => '1.8.3',
    'hosts' => 10000, 'ipv4' => 7500, 'ipv6' => 2500, 'workers' => 2, 'connections' => 32,
    'latency' => 'us', 'poll_s' => 1, 'cache_mib' => 50, 'fork_decisions_mib' => 43,
    'ticks_per_second' => (int) trim((new Process(['getconf', 'CLK_TCK']))->mustRun()->getOutput()),
    'config_sha256' => hash_file('sha256', __DIR__ . '/stock-10000/crowdsec-nginx-bouncer.conf.local'),
    'generator_sha256' => hash_file('sha256', __DIR__ . '/traffic.go'),
]);

$labs = [];
try {
    foreach (['stock', 'fork'] as $profile) {
        $lab = $labs[$profile] = new CrowdSecLab(2, $nginx);
        if ($profile === 'fork') {
            (new Process(['tar', '-xzf', $archive, '-C', $lab->dir, 'lib']))->mustRun();
            putenv("WAFFY_CROWDSEC_LUA_LIB=$lab->dir/lib");
        }
        stockStart($lab, $profile);
    }
    putenv('WAFFY_CROWDSEC_LUA_LIB');
    $state = published($labs['fork'], 10000);
    $pairs = file($labs['stock']->dir . '/traffic.txt');
    if ($state['release'] !== '1.0.0-rc.1' || $pairs !== file($labs['fork']->dir . '/traffic.txt')) {
        throw new RuntimeException('Unexpected release or different address sets.');
    }
    evidence(['traffic_sha256' => hash('sha256', implode('', $pairs)), 'release' => $state['release']]);

    if ($repeat === null) {
        compareHosts($labs, $generator, $pairs);
    } else {
        // Repeat one offered rate with longer windows, rotating each profile into each position.
        $targets = $labs + ['plain' => $labs['stock']];
        for ($round = 1; $round <= 3; ++$round) {
            foreach ($targets as $profile => $lab) {
                stockSample($profile, $lab, 'mostly-allowed', $round * 2, (int) $repeat, 10, 2, $generator);
            }
            $first = array_key_first($targets);
            $next = array_shift($targets);
            $targets[$first] = $next;
        }
    }
    foreach ($labs as $profile => $lab) {
        stockVerify($lab, $profile);
    }
    $health = published($labs['fork'], 10000);
    evidence(['health' => $health]);
    if ($health['failures_total'] || $health['rejections_total']) {
        throw new RuntimeException('Policy sync failure during comparison.');
    }
} finally {
    putenv('WAFFY_CROWDSEC_LUA_LIB');
    foreach ($labs as $lab) {
        $lab->close();
    }
}

/** @param array<string,CrowdSecLab> $labs */
function compareHosts(array $labs, string $generator, array $pairs): void
{
    // One generator at a time. Rotate the control and alternate the order of the two filters.
    $targets = $labs + ['plain' => $labs['stock']];
    for ($round = 1; $round <= 7; ++$round) {
        $filters = $round % 2 ? ['stock', 'fork'] : ['fork', 'stock'];
        $order = $filters;
        array_splice($order, ($round - 1) % 3, 0, ['plain']);
        foreach (['allow', 'block', 'mixed'] as $mode) {
            foreach ($order as $profile) {
                stockSample($profile, $targets[$profile], $mode, $round, 0, 3, 1, $generator);
            }
        }
        if ($round % 2 === 0) {
            if ($round === 4) {
                $order = array_reverse($order);
            }
            foreach ([1000, 2500, 5000] as $rate) {
                foreach ($order as $profile) {
                    stockSample($profile, $targets[$profile], 'mostly-allowed', $round, $rate, 5, 1, $generator);
                }
            }
        }
    }

    // Only change the client pool. The full 10,000 decisions remain loaded.
    for ($round = 1; $round <= 3; ++$round) {
        foreach ($round % 2 ? ['ipv4', 'ipv6'] : ['ipv6', 'ipv4'] as $family) {
            $pool = array_filter($pairs, static fn (string $pair) => str_contains($pair, ':') === ($family === 'ipv6'));
            foreach ($round % 2 ? ['stock', 'fork'] : ['fork', 'stock'] as $profile) {
                $lab = $labs[$profile];
                file_put_contents("$lab->dir/traffic.txt", implode('', $pool));
                stockSample($profile, $lab, 'allow', $round, 0, 3, 1, $generator, family: $family);
            }
        }
    }

    // Exclude the changing sentinel from timed reads. Observe it separately over loopback.
    unset($pairs[1]);
    foreach ($labs as $profile => $lab) {
        file_put_contents("$lab->dir/traffic.txt", implode('', $pairs));
        stockSample($profile, $lab, 'mixed', 8, 1000, 22, 1, $generator, true);
    }
}
