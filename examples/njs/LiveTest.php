<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\SocketDenyList;
use Turbo124\Waffy\Waffy;
use Turbo124\Waffy\WaffyServiceProvider;
use WaffyLab\Lab;

require_once __DIR__ . '/Lab.php';

#[CoversNothing]
class LiveTest extends TestCase
{
    protected const NATIVE = false;
    protected Lab $lab;
    protected SocketDenyList $client;

    protected function setUp(): void
    {
        $this->lab = new Lab(native: static::NATIVE);
        $this->client = $this->lab->client;
        $this->lab->start();
    }

    protected function tearDown(): void
    {
        $this->lab->close();
    }

    /** Probe the actual HTTP listener, never a simulated client-IP header. */
    protected function probe(int $expected, string $path = '/', string $host = '127.0.0.1'): int
    {
        $curl = curl_init("http://$host:{$this->lab->port}$path");
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 2,
        ]);
        $response = curl_exec($curl);
        if ($expected === 444) {
            self::assertSame(CURLE_GOT_NOTHING, curl_errno($curl));
            return 0;
        }
        self::assertSame($expected, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $this->lab->errors());
        self::assertMatchesRegularExpression('/X-Worker: (\d+)/i', $response);
        preg_match('/X-Worker: (\d+)/i', $response, $match);
        if ($expected === 200) {
            self::assertStringEndsWith("allowed\n", $response);
        }
        return (int) $match[1];
    }

    public function testLaravelAndSharedEnforcementWithoutReload(): void
    {
        $driver = $this->lab->native ? 'native' : 'njs';
        $app = new Application(__DIR__);
        try {
            $app->instance('config', new Repository(['waffy' => [
                'driver' => 'nginx', 'nginx_driver' => $driver, $driver . '_socket' => $this->lab->dir . '/waffy.sock',
            ]]));
            $app->register(WaffyServiceProvider::class);
            $app->boot();
            $waffy = $app->make(Waffy::class);
            $this->probe(200, '/v1/entries');
            $workers = $this->workerPids(200);
            self::assertTrue($waffy->addDeny('127.0.0.1'));
            self::assertSame($workers, $this->workerPids(403));
            $this->probe(444, '/drop');
            $this->probe(200, '/', '[::1]');
            $waffy->removeDeny('127.0.0.1/32');
            $this->probe(200);
        } finally {
            $app->flush();
            Application::setInstance(null);
        }
    }

    private function workerPids(int $expected, string $host = '127.0.0.1'): array
    {
        $workers = [];
        for ($i = 0; $i < 100 && count($workers) < 2; ++$i) {
            $workers[$this->probe($expected, '/', $host)] = true;
            usleep(1000);
        }
        self::assertCount(2, $workers);
        ksort($workers);
        return array_keys($workers);
    }

    public function testExactRemovalAndPartialBytePrefixes(): void
    {
        $this->client->addMany(['127.0.0.1/31', '127.0.0.1', '::1/127', '::1/127']);
        self::assertSame(['127.0.0.0/31', '127.0.0.1', '::/127'], $this->client->getDenyList());
        $this->client->removeDeny('127.0.0.1');
        $this->probe(403);
        $this->probe(403, '/', '[::1]');
        $this->client->replaceDenyList(['127.0.0.2/31', '::2/127']);
        $this->probe(200);
        $this->probe(200, '/', '[::1]');
        $this->client->clearDenyList();
        self::assertSame([], $this->client->getDenyList());
    }

    public function testExpiryAndGracefulRestart(): void
    {
        $this->client->addDeny('::1');
        $this->client->addDeny('127.0.0.1', 1);
        $this->probe(403);
        $before = $this->client->status();
        if ($this->lab->native) {
            $workers = $this->workerPids(403, '[::1]');
            $this->lab->reload();
            for ($i = 0; $i < 100; ++$i) {
                usleep(20000);
                if (!array_intersect($workers, $this->workerPids(403, '[::1]'))) {
                    break;
                }
            }
            self::assertLessThan(100, $i, $this->lab->errors());
        } else {
            $this->lab->stop();
            $this->lab->start();
        }
        self::assertSame($before['revision'], $this->client->status()['revision']);
        $this->probe(403, '/', '[::1]');
        usleep(1100000);
        $this->probe(200);
        self::assertSame(['::1'], $this->client->getDenyList());
    }

    public function testRefusesInvalidAndOversizedChangesWithoutPartialPublication(): void
    {
        $entries = array_map(static fn ($i) => long2ip(ip2long('192.0.0.0') + $i), range(0, 4094));
        $entries[] = '127.0.0.1';
        $this->client->replaceDenyList($entries);
        $before = $this->client->status();
        self::assertSame(4096, $before['count']);
        try {
            $this->client->addDeny('::1');
            self::fail('Expected capacity rejection');
        } catch (RuntimeException $e) {
            self::assertSame(507, $e->getCode());
        }

        $this->api('entries', ['keys' => ['7f000001/24'], 'ttl' => 0], 400);
        self::assertSame($before['revision'], $this->client->status()['revision']);
        self::assertCount(4096, $this->client->getDenyList());
        $this->probe(403);
        $this->probe(200, '/', '[::1]');
    }

    protected function api(string $path, ?array $body = null, int $expected = 200): array
    {
        $curl = curl_init("http://localhost/v1/$path");
        curl_setopt_array($curl, [
            CURLOPT_UNIX_SOCKET_PATH => $this->lab->dir . '/waffy.sock',
            CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $response = curl_exec($curl);
        self::assertSame($expected, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $response);

        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testPartialStaleAndCorruptSnapshotsNeverReplaceActivePolicy(): void
    {
        $this->client->addDeny('127.0.0.1');
        $id = bin2hex(random_bytes(16));
        $key = str_repeat('0', 31) . '1/128';
        $manifest = ['id' => $id, 'action' => 'begin', 'count' => 1, 'ttl' => 0, 'digest' => hash('sha256', $key)];
        $append = ['id' => $id, 'action' => 'append', 'offset' => 0, 'keys' => [$key]];
        $commit = ['id' => $id, 'action' => 'commit'];
        $this->api('snapshot', $manifest);
        $this->api('snapshot', $commit, 409);
        $this->api('snapshot', $append);
        $this->probe(403);
        $this->probe(200, '/', '[::1]');
        $this->client->addDeny('192.0.2.1');
        $this->api('snapshot', $commit, 409);
        $this->api('snapshot', $manifest);
        $append['keys'] = ['7f000002/32'];
        $this->api('snapshot', $append);
        $this->api('snapshot', $commit, 409);
        self::assertSame(['127.0.0.1', '192.0.2.1'], $this->client->getDenyList());
        $this->client->replaceDenyList(['::1']);
        $this->probe(200);
        $this->probe(403, '/', '[::1]');
    }

    public function testPagedExportsRejectRevisionChangesAndLargeReplacementsRecycleSlots(): void
    {
        $entries = array_map(static fn ($i) => '2001:db8::' . dechex($i), range(1, 1301));
        $this->client->replaceDenyList($entries);
        $first = $this->api('entries?limit=512');
        self::assertSame(512, $first['next']);
        $this->client->addMany(['127.0.0.1', '127.0.0.1/32']);
        $this->api('entries?offset=512&cursor=' . $first['cursor'], null, 409);
        $this->client->removeMany(array_slice($entries, 100, 201));
        self::assertSame(1101, $this->client->status()['count']);
        $this->client->replaceDenyList(['127.0.0.1']);
        $this->client->replaceDenyList($entries);
        sort($entries, SORT_STRING);
        self::assertSame($entries, $this->client->getDenyList());
    }

    public function testMixedDeadlinesRetainRenewalsAndCoveringNetworks(): void
    {
        $hosts = array_map(static fn ($i) => long2ip(ip2long('192.0.2.0') + $i), range(0, 255));
        $this->client->addMany($hosts, 1);
        $this->client->addMany(['127.0.0.0/31', '::/127'], 120);
        $this->client->addMany(['127.0.0.1', '::1', $hosts[1]], 1);
        $this->client->addDeny($hosts[1], 60);
        $this->client->addDeny($hosts[2]);
        $this->client->removeMany([$hosts[3], $hosts[255]]);
        usleep(1100000);
        self::assertSame(4, $this->client->status()['count']);
        self::assertSame(['127.0.0.0/31', $hosts[1], $hosts[2], '::/127'], $this->client->getDenyList());
        $this->probe(403);
        $this->probe(403, '/', '[::1]');
        $this->client->removeMany(['127.0.0.0/31', '::/127']);
        $this->probe(200);
        $this->probe(200, '/', '[::1]');
    }

    public function testIncrementalIndexAgreesWithAnIndependentSetAfterMixedUpdates(): void
    {
        $random = new Random\Randomizer(new Random\Engine\Mt19937(124));
        $expected = [];
        for ($step = 0; $step < 120; ++$step) {
            $address = long2ip(ip2long('192.0.2.0') + $random->getInt(0, 31));
            if ($random->getInt(0, 2)) {
                $this->client->addDeny($address, $step % 3 ? $random->getInt(60, 120) : null);
                $expected[$address] = true;
            } else {
                $this->client->removeDeny($address);
                unset($expected[$address]);
            }
            if ($step % 10 === 9) {
                ksort($expected, SORT_STRING);
                self::assertSame(array_keys($expected), $this->client->getDenyList());
                self::assertSame(count($expected), $this->client->status()['count']);
            }
        }
    }
}
