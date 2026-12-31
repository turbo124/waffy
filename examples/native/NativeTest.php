<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\Native;

require_once __DIR__ . '/../njs/LiveTest.php';

#[CoversNothing]
final class NativeTest extends LiveTest
{
    protected const NATIVE = true;

    public function testMetricsAndColdStartAreExplicit(): void
    {
        self::assertInstanceOf(Native::class, $this->client);
        $this->client->addDeny('127.0.0.1', 60);
        $this->probe(403);
        $this->probe(444, '/drop');
        $this->probe(200, '/', '[::1]');
        $status = $this->api('metrics');
        self::assertSame(1, $status['allowed']);
        self::assertSame(2, $status['blocked']);
        self::assertSame(1, $status['expiring']);
        self::assertSame(4095, $status['available']);
        self::assertLessThan($status['capacity'], $status['freePagesBytes']);
        $this->lab->stop();
        $this->lab->start();
        self::assertSame(0, $this->client->status()['revision']);
        self::assertSame([], $this->client->getDenyList());
        $this->probe(200);
    }

    public function testAllPrefixLengthsAndBothDefaultRoutes(): void
    {
        foreach (['127.0.0.1' => 32, '::1' => 128] as $ip => $width) {
            $host = $width === 32 ? $ip : '[::1]';
            $keys = array_map(static fn ($bits) => "$ip/$bits", range(0, $width));
            $this->client->addMany($keys);
            self::assertCount($width + 1, $this->client->getDenyList());
            foreach ($keys as $key) {
                $this->probe(403, '/', $host);
                $this->client->removeDeny($key);
            }
            $this->probe(200, '/', $host);
        }
    }

    public function testFullBatchAndFailedChangesLeaveRenewalsIntact(): void
    {
        $addresses = array_map(static fn ($i) => '2001:db8::' . dechex($i), range(1, 4096));
        $this->client->addMany($addresses, 60);
        $this->client->addDeny($addresses[1]);
        $before = $this->client->status();
        self::assertSame(4095, $before['expiring']);
        $this->api('entries', ['keys' => [
            bin2hex(inet_pton($addresses[1])) . '/128', '7f000001/32',
        ], 'ttl' => 20], 507);
        foreach (['00000000/00', '00000000/33', '::/0', "00000000/0\0", 1, null] as $invalid) {
            $this->api('entries', ['keys' => ['7f000001/32', $invalid], 'ttl' => 0], 400);
        }
        $this->api('entries', ['keys' => ['7f000001/32'], 'ttl' => 1.5], 400);
        $this->api('entries', ['keys' => array_fill(0, 4097, '7f000001/32'), 'ttl' => 0], 400);
        self::assertSame($before, $this->client->status());
        $this->probe(200);
        $this->client->removeMany($addresses);
        self::assertSame([], $this->client->getDenyList());
        self::assertSame(0, $this->client->status()['expiring']);
    }

    public function testExpiryInvalidatesExportCursorWithoutInvalidatingPolicyRevision(): void
    {
        $this->client->addDeny('127.0.0.1', 1);
        $this->client->addMany(array_map(static fn ($i) => long2ip(0x0a000000 + $i), range(1, 513)));
        $page = $this->api('entries');
        usleep(1100000);
        $this->probe(200);
        $this->api('entries?offset=512&cursor=' . $page['cursor'], null, 409);
        self::assertSame($page['revision'], $this->client->status()['revision']);
        self::assertCount(513, $this->client->getDenyList());
    }

    public function testTrafficSeesStableDecisionsDuringFullReplacements(): void
    {
        $entries = array_map(static fn ($i) => long2ip(0x0a000000 + $i), range(1, 4095));
        $entries[] = '::1';
        $this->client->replaceDenyList($entries);
        $traffic = new Process([
            PHP_BINARY, __DIR__.'/../njs/scale/traffic.php', (string) $this->lab->port,
            '', 'mixed', '16', '1000', '1',
        ]);
        $traffic->start();
        try {
            self::assertTrue($traffic->waitUntil(static fn ($type, $out) => str_contains($out, 'ready')));
            for ($i = 0; $i < 10; ++$i) {
                $entries[0] = "192.0.2.$i";
                $this->client->replaceDenyList($entries);
                self::assertTrue($traffic->isRunning(), 'Traffic finished before publication');
            }
            self::assertSame(0, $traffic->wait(), $traffic->getErrorOutput());
            $result = json_decode(explode("\n", $traffic->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
            self::assertGreaterThan(0, $result['requests']);
            self::assertSame(0, $result['errors']);
            self::assertSame(11, $this->client->status()['revision']);
        } finally {
            $traffic->stop();
        }
    }

    public function testApiRejectsTcpEvenWhenMisconfigured(): void
    {
        $config = $this->lab->dir . '/nginx.conf';
        $template = file_get_contents($config);
        file_put_contents($config, str_replace('waffy_filter deny;',
            'waffy_filter deny; location = /v1/health { waffy_api; }', $template));
        $this->lab->reload();
        $curl = curl_init("http://127.0.0.1:{$this->lab->port}/v1/health");
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        for ($i = 0; $i < 100; ++$i) {
            usleep(20000);
            $result = curl_exec($curl);
            if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 403) {
                break;
            }
        }
        self::assertSame('Unix socket required', json_decode($result, true)['error'] ?? null, $this->lab->errors());
        self::assertSame('native', $this->api('health')['driver']);
    }

    public function testUndersizedZoneFailsConfigurationValidation(): void
    {
        $dir = $this->lab->dir;
        $binary = getenv('NGINX_BIN') ?: __DIR__.'/../njs/.runtime/usr/sbin/nginx';
        $config = str_replace('waffy_zone waffy 2m 4096;', 'waffy_zone waffy 64k 4096;',
            file_get_contents("$dir/nginx.conf"));
        file_put_contents("$dir/small.conf", $config);
        $check = new Process([$binary, '-p', "$dir/", '-c', "$dir/small.conf", '-e', 'stderr', '-t']);
        self::assertNotSame(0, $check->run());
        self::assertStringContainsString('insufficient zone memory', $check->getErrorOutput());
    }

    public function testResizingDuringReloadCannotDiscardPolicy(): void
    {
        $this->client->addDeny('127.0.0.1');
        $config = $this->lab->dir . '/nginx.conf';
        file_put_contents($config, str_replace('waffy_zone waffy 2m', 'waffy_zone waffy 4m',
            file_get_contents($config)));
        $this->lab->reload();
        for ($i = 0; $i < 100; ++$i) {
            usleep(20000);
            if (str_contains($this->lab->errors(), 'cannot change zone')) {
                break;
            }
        }
        self::assertLessThan(100, $i, $this->lab->errors());
        self::assertSame(1, $this->client->status()['revision']);
        $this->probe(403);
    }
}
