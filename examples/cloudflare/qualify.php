<?php

declare(strict_types=1);

use Turbo124\Waffy\Cloudflare;
use Turbo124\Waffy\Fleet;
use Turbo124\Waffy\Fleet\Edge;
use Turbo124\Waffy\NativePolicy;

require __DIR__ . '/../../vendor/autoload.php';

if (count($argv) !== 3 || !in_array($argv[1], ['--live-test-list', '--resume-cleanup'], true)
    || !str_starts_with($argv[2], '/')) {
    fwrite(STDERR, "Usage: qualify.php --live-test-list|--resume-cleanup /absolute/test.sqlite\n");
    exit(64);
}

function verifyEdge(Fleet $fleet, Edge $edge): void
{
    $deadline = hrtime(true) + 180_000_000_000;
    do {
        $result = $fleet->reconcile('test', $edge);
        echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
        if ($result['current']) {
            return;
        }
        sleep(2);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException('Test operation timed out.');
}

umask(0077);
try {
    $account = (string) getenv('WAFFY_TEST_CLOUDFLARE_ACCOUNT_ID');
    $list = (string) getenv('WAFFY_TEST_CLOUDFLARE_LIST_ID');
    $api = new Cloudflare($account, $list, (string) getenv('WAFFY_TEST_CLOUDFLARE_TOKEN'));
    $edge = new Edge($api);
    $path = $argv[2];
    $fresh = $argv[1] === '--live-test-list';
    $marker = hash('sha256', $api->identity());
    if ($fresh) {
        if (!$api->isUnusedIpList('waffy_qualification')) {
            throw new RuntimeException('Expected unused, empty waffy_qualification IP list.');
        }
        NativePolicy::initialize($path, 2);
        $file = fopen("$path.test", 'xb');
        if (!$file || fwrite($file, $marker) !== strlen($marker)) {
            throw new RuntimeException('Test marker unavailable.');
        }
        fclose($file);
    } elseif (!is_file("$path.test") || file_get_contents("$path.test") !== $marker) {
        throw new RuntimeException('Test marker mismatch.');
    }
    $fleet = new Fleet($path);
    $ips = ['192.0.2.81', '2001:db8:1::/64'];
    try {
        if ($fresh) {
            $fleet->policy->blockMany($ips, 'qualify', 600);
            verifyEdge($fleet, $edge);
            if (array_diff($ips, $api->getDenyList())) {
                throw new RuntimeException('Missing test items.');
            }
        }
    } finally {
        $fleet->policy->unblockMany($ips, 'cleanup');
        verifyEdge($fleet, $edge);
        if (!$api->isUnusedIpList('waffy_qualification')) {
            throw new RuntimeException('Test list cleanup incomplete.');
        }
    }
    echo "Test list verified empty.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Qualification failed (' . get_class($e) . "). Check the dedicated test list and resume cleanup with the same database.\n");
    exit(1);
}
