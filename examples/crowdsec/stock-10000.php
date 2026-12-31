<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/hosts-10000.php';

$option = $argv[1] ?? '';
if (!in_array($option, ['', '--full', '--clients'], true)) {
    throw new InvalidArgumentException('Expected --full, --clients or no argument.');
}
$full = $option === '--full';
$clients = $option === '--clients';
[$rounds, $warmup, $seconds] = $full ? [7, 10, 30] : [7, 1, 3];
if ($clients) {
    $rounds = 3;
}
evidence(compact('option', 'nginx', 'generator', 'rounds', 'warmup', 'seconds', 'hash') + [
    'stock' => '1.2.6', 'hosts' => 10000, 'ipv4' => 7500, 'ipv6' => 2500, 'workers' => 2,
    'connections' => 32, 'latency' => 'us', 'poll_s' => 1, 'ticks_per_second' => (int) trim((new Process(['getconf', 'CLK_TCK']))->mustRun()->getOutput()),
]);

function stockClients(CrowdSecLab $lab, string $generator, int $rounds): void
{
    // Keep the entire policy resident while changing only the request distribution.
    foreach ([1000, 2500] as $rate) {
        foreach (['plain', 'tuned'] as $profile) {
            stockSample($profile, $lab, 'mostly-allowed', 1, $rate, 10, 1, $generator);
        }
    }
    $file = "$lab->dir/traffic.txt";
    $pairs = file($file);
    for ($round = 1; $round <= $rounds; ++$round) {
        foreach ($round % 2 ? ['ipv4', 'ipv6'] : ['ipv6', 'ipv4'] as $family) {
            $pool = array_filter($pairs, static fn (string $pair) => str_contains($pair, ':') === ($family === 'ipv6'));
            file_put_contents($file, implode('', $pool));
            stockSample('tuned', $lab, 'allow', $round, 0, 3, 1, $generator, family: $family);
        }
    }
}

/** @param array<string,CrowdSecLab> $labs */
function stockCompare(array $labs, string $generator, int $rounds, int $seconds, int $warmup): void
{
    // Alternate request order. The two stock instances use independent LAPIs.
    // At most one load generator is running at any time.
    foreach ([1000, 2500, 5000] as $rate) {
        foreach (['plain', 'tuned'] as $profile) {
            stockSample($profile, $labs[$profile], 'mixed', 1, $rate, 10, 1, $generator);
        }
    }
    for ($round = 1; $round <= $rounds; ++$round) {
        $order = $round % 2 ? ['plain', 'tuned'] : ['tuned', 'plain'];
        if ($round <= 3) {
            array_splice($order, $round - 1, 0, ['previous']);
        }
        foreach (['allow', 'block', 'mixed'] as $mode) {
            foreach ($order as $profile) {
                stockSample($profile, $labs[$profile], $mode, $round, 0, $seconds, $warmup, $generator);
            }
        }
    }

    // Remove the changing sentinel from the random traffic pool during the churn test.
    $file = $labs['tuned']->dir . '/traffic.txt';
    $pairs = file($file);
    unset($pairs[1]);
    file_put_contents($file, implode('', $pairs));
    stockSample('tuned', $labs['tuned'], 'mixed', 8, 1000, 22, 1, $generator, true);
}

$labs = [];
try {
    foreach ($clients ? ['tuned'] : ['tuned', 'previous'] as $profile) {
        $labs[$profile] = new CrowdSecLab(2, $nginx);
        stockStart($labs[$profile], $profile);
    }
    if ($clients) {
        stockClients($labs['tuned'], $generator, $rounds);
    } else {
        stockCompare($labs + ['plain' => $labs['tuned']], $generator, $rounds, $seconds, $warmup);
    }

    foreach ($labs as $profile => $lab) {
        stockVerify($lab, $profile);
    }
} catch (Throwable $error) {
    foreach (['previous', 'tuned'] as $profile) {
        if (isset($labs[$profile])) {
            fwrite(STDERR, $labs[$profile]->diagnostics());
        }
    }
    throw $error;
} finally {
    foreach ($labs as $lab) {
        $lab->close();
    }
}
