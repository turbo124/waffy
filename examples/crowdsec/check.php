<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Turbo124\Waffy\Waffy;
use Turbo124\Waffy\WaffyServiceProvider;

require __DIR__ . '/probes.php';

function allWorkers(CrowdSecLab $lab, string $ip, int $expected): void
{
    $workers = [];
    for ($i = 0; count($workers) < $lab->workers && $i < 500; ++$i) {
        [$status, $pid] = probe($lab, $ip, 'guarded');
        if ($status !== $expected) {
            throw new RuntimeException("Worker $pid returned $status instead of $expected for $ip.");
        }
        $workers[$pid] = true;
        usleep(1000);
    }
    if (count($workers) !== $lab->workers) {
        throw new RuntimeException('Did not observe every worker.');
    }
}

$lab = new CrowdSecLab();
$app = new Application(__DIR__);
try {
    $lab->setup();
    $lab->cli('decisions', 'add', '-i', '127.0.0.77', '--reason', 'another-owner');
    $lab->cli('allowlists', 'create', 'trusted', '-d', 'lab');
    $lab->cli('allowlists', 'add', 'trusted', '127.0.0.99');
    $app->instance('config', new Repository(['waffy' => [
        'driver' => 'nginx', 'nginx_driver' => 'crowdsec',
        'crowdsec_url' => $lab->url, 'crowdsec_machine' => 'waffy',
        'crowdsec_password' => $lab->password(),
    ]]));
    $app->register(WaffyServiceProvider::class);
    $app->boot();
    $waffy = $app->make(Waffy::class);
    try {
        $waffy->addDeny('127.0.0.99');
        throw new LogicException('Allowlist preflight failed.');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'allowlisted')) {
            throw $e;
        }
    }
    $waffy->addDeny('::1');
    $lab->startNginx();
    expectStatus($lab, '::1', 503, 'guarded');
    if (getenv('WAFFY_CROWDSEC_LUA_LIB')) {
        expectStatus($lab, '::1', 503);
    }
    $result = ['cold_guard' => 503, 'first_block_ms' => waitStatus($lab, '::1', 403, cold: true)];
    allWorkers($lab, '::1', 403);
    allWorkers($lab, '127.0.0.77', 403);
    expectStatus($lab, '127.0.0.99', 200);
    $waffy->addDeny('127.0.0.9/31');
    $result['cidr_add_ms'] = waitStatus($lab, '127.0.0.8', 403);
    allWorkers($lab, '127.0.0.9', 403);
    expectStatus($lab, '127.0.0.10', 200);
    $waffy->removeDeny('127.0.0.9');
    $waffy->removeDeny('::1');
    $result['remove_ms'] = waitStatus($lab, '::1', 200);
    allWorkers($lab, '127.0.0.9', 403);
    $waffy->addDeny('::1/127');
    $result['ipv6_range_ms'] = waitStatus($lab, '::1', 403);
    $waffy->removeDeny('127.0.0.8/31');
    waitStatus($lab, '127.0.0.9', 200);
    $start = hrtime(true);
    $lab->client(5)->addDeny('127.0.0.5');
    waitStatus($lab, '127.0.0.5', 403);
    waitStatus($lab, '127.0.0.5', 200);
    $result['ttl_5s_elapsed_ms'] = ms($start);
    $lab->stopApi();
    sleep(2);
    allWorkers($lab, '::1', 403);
    allWorkers($lab, '127.0.0.1', 200);
    try {
        $waffy->addDeny('127.0.0.33');
        throw new LogicException('Write succeeded while LAPI was offline.');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'unavailable')) {
            throw $e;
        }
    }
    $lab->startApi();
    $waffy->addDeny('127.0.0.33');
    $result['after_outage_ms'] = waitStatus($lab, '127.0.0.33', 403);
    $waffy->clearDenyList();
    waitStatus($lab, '127.0.0.33', 200);
    allWorkers($lab, '::1', 200);
    allWorkers($lab, '127.0.0.77', 403);
    $result['other_owner_remaining'] = countCache($lab, 1);
    $result['workers'] = $lab->workers;
    $result['ok'] = true;
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $lab->diagnostics() . "\n");
    throw $e;
} finally {
    $app->flush();
    Application::setInstance(null);
    $lab->close();
}
