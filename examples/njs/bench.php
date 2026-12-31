<?php

declare(strict_types=1);

use WaffyLab\Lab;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/Lab.php';

// Sequential requests over keep-alive. These numbers include the local client.
function measure(int $port, string $path, int $expected): array
{
    $curl = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($curl, [CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
    $samples = [];
    for ($i = -100; $i < 2000; ++$i) {
        $start = hrtime(true);
        $response = curl_exec($curl);
        $micros = (hrtime(true) - $start) / 1000;
        if ($response === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== $expected) {
            throw new RuntimeException("Unexpected response on /$path");
        }
        if ($i >= 0) {
            $samples[] = $micros;
        }
    }
    sort($samples, SORT_NUMERIC);

    return [$samples[999], $samples[1899], $samples[1979]];
}

$lab = new Lab();
try {
    $entries = array_map(static fn ($i) => long2ip(ip2long('192.0.0.0') + $i), range(0, 4095));
    file_put_contents($lab->dir . '/benchmark.geo', implode(" 1;\n", $entries) . " 1;\n");
    $lab->start(benchmark: true);

    echo "2,000 sequential loopback requests per case, microseconds\n";
    printf("%-28s %10s %10s %10s\n", 'Case', 'p50', 'p95', 'p99');
    $report = static function (string $name, string $path = '', int $expected = 200) use ($lab): void {
        printf("%-28s %10.1f %10.1f %10.1f\n", $name, ...measure($lab->port, $path, $expected));
    };
    $report('Plain Nginx', 'plain');
    $report('Native geo, 4096 hosts', 'geo');
    $report('njs, empty');
    $lab->client->replaceDenyList(array_slice($entries, 0, 1000));
    $report('njs, 1000 hosts');
    $start = hrtime(true);
    $lab->client->replaceDenyList($entries);
    $publishMs = (hrtime(true) - $start) / 1e6;
    $report('njs, 4096 hosts');
    $lab->client->replaceDenyList(['10.0.0.0/8', '192.0.2.0/24', '198.51.100.0/25', '203.0.113.0/27']);
    $report('njs, four prefix lengths');
    $start = hrtime(true);
    $lab->client->addDeny('127.0.0.1');
    $updateMs = (hrtime(true) - $start) / 1e6;
    $report('njs, blocked', '', 403);
    printf("4096-host snapshot %.2f ms, single add to four networks %.2f ms\n", $publishMs, $updateMs);
} finally {
    $lab->close();
}
