<?php

declare(strict_types=1);

require __DIR__ . '/probes.php';

if (!getenv('WAFFY_CROWDSEC_LUA_LIB')) {
    throw new InvalidArgumentException('This test requires the modified Lua bouncer.');
}

function waitForPublication(CrowdSecLab $lab, string $previous): string
{
    $start = hrtime(true);
    do {
        $current = probe($lab, path: 'version')[2];
        if ($current !== 'none' && $current !== $previous && probe($lab, path: 'ready')[2] === 'ready') {
            return $current;
        }
        usleep(50000);
    } while (ms($start) < 60000);
    throw new RuntimeException('Expected a new, complete policy.');
}

$lab = new CrowdSecLab();
try {
    $lab->setup();
    $size = CrowdSecLab::MAX_DECISIONS;
    $client = $lab->client();
    seed($lab, $size);
    $result = ['cold' => warm($lab)];
    $result['initial'] = countCache($lab, $size);
    $version = probe($lab, path: 'version')[2];

    // The upstream LAPI has its own capacity and accepts this extra item.
    // Reject the delta and the subsequent snapshot without losing a ban.
    $client->addDeny('127.0.0.99');
    $start = hrtime(true);
    do {
        $errors = substr_count((string) file_get_contents("$lab->dir/nginx.log"), 'policy exceeds 100000 entries');
        if (ms($start) > 60000) {
            throw new RuntimeException('Expected both over-capacity updates to be rejected.');
        }
        usleep(50000);
    } while ($errors < 2);
    if (probe($lab, path: 'version')[2] !== $version || probe($lab, path: 'ready')[2] !== 'pending') {
        throw new RuntimeException('Rejected policy changed the active version or reported ready.');
    }
    expectStatus($lab, '127.0.0.99', 503, 'guarded');
    expectStatus($lab, '127.0.0.3', 403);
    expectStatus($lab, '::1', 403);
    expectStatus($lab, '127.0.0.1', 200);
    $health = json_decode(probe($lab, path: 'status')[2], true, flags: JSON_THROW_ON_ERROR);
    if ($health['ready'] || $health['rejections_total'] < 2 || $health['error'] !== 'capacity'
        || $health['active'] !== $size || $health['version'] !== $version) {
        throw new RuntimeException('Capacity alarm or last good policy missing.');
    }
    $result['rejections'] = $health['rejections_total'];
    $result['free_bytes'] = $health['free_bytes'];
    $result['after_rejection'] = countCache($lab, $size);

    $client->removeDeny('127.0.0.99');
    $version = waitForPublication($lab, $version);
    $result['after_correction'] = countCache($lab, $size);

    // Abruptly end only the lab worker with the polling timer. The master
    // should replace it and publish a fresh snapshot using the surviving cache.
    $start = hrtime(true);
    $lab->terminateWriter();
    $version = waitForPublication($lab, $version);
    $result['replacement_ms'] = ms($start);
    $result['after_worker_exit'] = countCache($lab, $size);
    expectStatus($lab, '127.0.0.3', 403, 'guarded');

    $config = file_get_contents("$lab->dir/bouncer.conf");
    file_put_contents("$lab->dir/bouncer.conf", $config . "SCENARIOS_NOT_CONTAINING=waffy\n");
    $lab->reloadNginx();
    $version = waitForPublication($lab, $version);
    $result['after_filter'] = countCache($lab, 0);
    expectStatus($lab, '127.0.0.3', 200, 'guarded');
    expectStatus($lab, '::1', 200, 'guarded');

    file_put_contents("$lab->dir/bouncer.conf", $config);
    $lab->reloadNginx();
    waitForPublication($lab, $version);
    $result['after_reload'] = countCache($lab, $size);
    expectStatus($lab, '127.0.0.3', 403, 'guarded');
    expectStatus($lab, '::1', 403, 'guarded');
    echo json_encode($result + ['ok' => true], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $lab->diagnostics() . "\n");
    throw $e;
} finally {
    $lab->close();
}
