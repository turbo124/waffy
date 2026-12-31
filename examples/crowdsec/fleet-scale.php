<?php

declare(strict_types=1);

use Turbo124\Waffy\Fleet;
use Turbo124\Waffy\Fleet\Origin;
use Turbo124\Waffy\NativePolicy;

require __DIR__ . '/probes.php';

if (!getenv('WAFFY_CROWDSEC_LUA_LIB')) {
    throw new RuntimeException('Expected the modified bouncer.');
}

$lab = new CrowdSecLab();
try {
    $lab->setup();
    $key = $lab->cli('bouncers', 'add', 'verification', '-o', 'raw');
    $lab->startNginx();
    $target = new Origin($lab->client(), $key, "http://127.0.0.1:$lab->port");
    $db = "$lab->dir/desired.sqlite";
    $policy = NativePolicy::initialize($db, 100000);
    $entries = ['::1', '127.0.0.3', '192.0.2.0/24', '2001:db8:9::/53'];
    for ($i = count($entries); $i < 100000; ++$i) {
        $entries[] = $i % 4 ? long2ip(0x0a000000 + $i) : sprintf('2001:db8:1::%x:%x', $i >> 16, $i & 65535);
    }
    $policy->blockMany($entries, 'seed');
    unset($entries);
    foreach ([100000, 0] as $count) {
        if (!$count) {
            $policy->clearDenyList('clear');
        }
        $start = hrtime(true);
        do {
            $status = (new Fleet($db))->reconcile('lab', $target);
            echo json_encode(['expected' => $count, 'elapsed_ms' => ms($start), 'peak_bytes' => memory_get_peak_usage(true)] + $status), "\n";
            if (ms($start) > 480000 || $status['state'] === 'error') {
                throw new RuntimeException('Fleet qualification failed.');
            }
            if (!$status['current']) {
                sleep(1);
            }
        } while (!$status['current']);
        countCache($lab, $count);
        expectStatus($lab, '127.0.0.3', $count ? 403 : 200);
        expectStatus($lab, '::1', $count ? 403 : 200);
        expectStatus($lab, '127.0.0.1', 200);
    }
} finally {
    $lab->close();
}
