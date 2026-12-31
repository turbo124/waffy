<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/Lab.php';
require __DIR__ . '/../njs/scale/stats.php';
require __DIR__ . '/../njs/scale/parallel.php';

function ms(int $start): float
{
    return round((hrtime(true) - $start) / 1e6, 2);
}

function probe(CrowdSecLab $lab, string $source = '127.0.0.1', string $path = ''): array
{
    $host = $source === '::1' ? '[::1]' : '127.0.0.1';
    $curl = curl_init("http://$host:$lab->port/$path");
    curl_setopt_array($curl, [
        CURLOPT_INTERFACE => $source, CURLOPT_PROXY => '', CURLOPT_HEADER => true,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 480,
    ]);
    $response = curl_exec($curl);
    if (!$response || !preg_match('/X-Worker: (\d+)/i', $response, $match)) {
        throw new RuntimeException("Missing worker response for $source. " . curl_error($curl));
    }
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (int) $match[1], trim(explode("\r\n\r\n", $response, 2)[1])];
}

function expectStatus(CrowdSecLab $lab, string $ip, int $expected, string $path = ''): void
{
    [$status] = probe($lab, $ip, $path);
    if ($status !== $expected) {
        throw new RuntimeException("Expected HTTP $expected for $ip on /$path, got $status.");
    }
}

function waitStatus(CrowdSecLab $lab, string $ip, int $expected, int $timeout = 10, bool $cold = false): float
{
    $start = hrtime(true);
    do {
        [$status] = probe($lab, $ip);
        if ($status === $expected) {
            return ms($start);
        }
        if (!in_array($status, $cold ? [200, 403, 503] : [200, 403], true)) {
            throw new RuntimeException("Unexpected HTTP $status.");
        }
        usleep(20000);
    } while (ms($start) < 1000 * $timeout);
    throw new RuntimeException("Timed out waiting for $ip to return $expected.");
}

function warm(CrowdSecLab $lab): array
{
    $start = hrtime(true);
    $lab->startNginx();
    $listening = ms($start);
    [$first] = probe($lab, '::1');
    while (probe($lab, path: 'ready')[2] !== 'ready') {
        if (ms($start) > 480000) {
            throw new RuntimeException('No complete initial stream within 480 seconds.');
        }
        usleep(25000);
    }
    expectStatus($lab, '::1', 403);
    expectStatus($lab, '127.0.0.1', 200);
    return ['listening_ms' => $listening, 'first_ipv6_status' => $first, 'ready_ms' => ms($start)];
}

function countCache(CrowdSecLab $lab, int $expected): int
{
    $count = probe($lab, path: 'count')[2];
    if ($count !== (string) $expected) {
        throw new RuntimeException("Expected $expected cached decisions, got $count.");
    }

    return $expected;
}

function seed(CrowdSecLab $lab, int $size, bool $incremental = false): void
{
    if ($size < 1 || $size > CrowdSecLab::MAX_DECISIONS) {
        throw new InvalidArgumentException('CrowdSec lab policies are limited to 100,000 entries.');
    }
    $geo = fopen("$lab->dir/geo.conf", 'wb');
    // Same addresses as the njs/native scale fixture.
    $hosts = ['::1', '127.0.0.3', '198.51.100.0/24', '2001:db8:ffff::/53'];
    for ($i = 0; $i < $size; ++$i) {
        $value = $hosts[$i] ?? ($i % 4 === 0
            ? sprintf('2001:db8:1::%x:%x', $i >> 16, $i & 65535)
            : long2ip(0x0a000000 + $i));
        fwrite($geo, "$value 1;\n");
    }
    fclose($geo);
    if ($incremental) {
        // Explicitly start the bouncer with an empty LAPI. Never expose this
        // route to traffic during the initial import.
        $lab->startNginx();
        $start = hrtime(true);
        while (probe($lab, path: 'ready')[2] !== 'ready') {
            if (ms($start) > 15000) {
                throw new RuntimeException('No empty initial stream.');
            }
            usleep(25000);
        }
        countCache($lab, 0);
    }

    $client = $lab->client();
    $batch = [];
    $geo = fopen("$lab->dir/geo.conf", 'rb');
    $i = 0;
    while (($line = fgets($geo)) !== false) {
        $value = explode(' ', $line, 2)[0];
        // Put a routable sentinel in the final batch for incremental imports.
        if (!$incremental || $value !== '127.0.0.3') {
            $batch[] = $value;
        }
        if ($incremental && $i === $size - 1) {
            $batch[] = '127.0.0.3';
        }
        if (count($batch) === 1000 || $i === $size - 1) {
            $client->addMany($batch);
            $batch = [];
        }
        if (($i + 1) % 100000 === 0) {
            fprintf(STDERR, "Submitted %d decisions\n", $i + 1);
        }
        ++$i;
    }
    fclose($geo);
    if ($incremental) {
        waitStatus($lab, '127.0.0.3', 403, 120);
        // Give the final poll time to finish processing the sentinel batch.
        sleep(2);
    }
}
