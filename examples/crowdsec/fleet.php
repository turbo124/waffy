<?php

declare(strict_types=1);

use Turbo124\Waffy\Fleet;
use Turbo124\Waffy\Fleet\Origin;
use Turbo124\Waffy\NativePolicy;

require __DIR__ . '/probes.php';

if (!getenv('WAFFY_CROWDSEC_LUA_LIB')) {
    throw new RuntimeException('Set WAFFY_CROWDSEC_LUA_LIB to the capped fork.');
}

function converge(Fleet $fleet, array $targets, string $expected = 'verified'): void
{
    $start = hrtime(true);
    do {
        foreach ($targets as $name => $target) {
            $state = $fleet->reconcile($name, $target);
            if ($state['state'] === $expected && $state['current'] === ($expected === 'verified')) {
                unset($targets[$name]);
            }
        }
        if (ms($start) > 20000) {
            throw new RuntimeException('Delivery timeout ' . json_encode($state));
        }
        usleep(100000);
    } while ($targets);
}

$labs = $targets = [];
try {
    foreach (['canary', 'east', 'west'] as $name) {
        $lab = $labs[$name] = new CrowdSecLab();
        $lab->setup();
        $key = $lab->cli('bouncers', 'add', 'verification', '-o', 'raw');
        $options = $name === 'canary' ? "SHADOW_MODE=true\n" : "STALE_ACTION=reject\nSTALE_AFTER=3\n";
        file_put_contents("$lab->dir/bouncer.conf.local", $options);
        $lab->startNginx();
        $targets[$name] = new Origin($lab->client(), $key, "http://127.0.0.1:$lab->port");
    }
    $db = $labs['canary']->dir . '/fleet.sqlite';
    $policy = NativePolicy::initialize($db, 100000);
    $fleet = new Fleet($db);
    $policy->blockMany(['127.0.0.3', '2001:db8:2::1/64', '::1'], 'initial');
    $canary = $labs['canary'];
    converge($fleet, ['canary' => $targets['canary']], 'shadow');
    expectStatus($canary, '127.0.0.3', 200);
    if (!preg_match('/waffy_policy_shadow_blocks_total [1-9]/', probe($canary, path: 'metrics')[2])) {
        throw new RuntimeException('Missing shadow counter.');
    }
    unlink("$canary->dir/bouncer.conf.local");
    $canary->reloadNginx();
    converge($fleet, ['canary' => $targets['canary']]);
    waitStatus($canary, '127.0.0.3', 403);
    converge($fleet, $targets);
    foreach ($labs as $lab) {
        expectStatus($lab, '127.0.0.3', 403);
        expectStatus($lab, '::1', 403);
        expectStatus($lab, '127.0.0.1', 200);
    }
    $west = $labs['west'];
    $west->stopApi();
    $policy->unblockMany(['127.0.0.3'], 'lift');
    if ($fleet->reconcile('west', $targets['west'])['state'] !== 'error') {
        throw new RuntimeException('Unreachable origin acknowledged a revision.');
    }
    $policy->blockMany(['127.0.0.5'], 'later');
    converge($fleet, array_diff_key($targets, ['west' => true]));
    waitStatus($west, '127.0.0.1', 503, 10, true);
    $west->startApi();
    $fleet = new Fleet($db);
    converge($fleet, $targets);
    foreach ($labs as $lab) {
        expectStatus($lab, '127.0.0.3', 200);
        expectStatus($lab, '127.0.0.5', 403);
    }
    // Simulate external drift without changing the desired revision.
    $west->client()->removeDeny('127.0.0.5');
    waitStatus($west, '127.0.0.5', 200);
    converge($fleet, $targets);
    expectStatus($west, '127.0.0.5', 403);
    $policy->blockMany(['127.0.0.7'], 'expire', 5);
    converge($fleet, $targets);
    waitStatus($west, '127.0.0.7', 200);
    converge($fleet, $targets);
    $policy->clearDenyList('reset');
    converge($fleet, $targets);
    foreach ($labs as $name => $lab) {
        expectStatus($lab, '::1', 200);
        echo json_encode($fleet->status($name), JSON_THROW_ON_ERROR), "\n";
    }
} catch (Throwable $error) {
    foreach ($labs as $lab) {
        fwrite(STDERR, $lab->diagnostics());
    }
    throw $error;
} finally {
    foreach ($labs as $lab) {
        $lab->close();
    }
}
