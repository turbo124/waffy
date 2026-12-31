<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\Cloudflare;
use Turbo124\Waffy\CrowdSec;
use Turbo124\Waffy\Fleet;
use Turbo124\Waffy\Fleet\Delivery;
use Turbo124\Waffy\Fleet\Edge;
use Turbo124\Waffy\Fleet\Origin;
use Turbo124\Waffy\Fleet\RateLimited;
use Turbo124\Waffy\NativePolicy;
use Turbo124\Waffy\Policy\Database;

#[PHPUnit\Framework\Attributes\RequiresPhpExtension('pdo_sqlite')]
#[CoversClass(Fleet::class)]
#[CoversClass(Delivery::class)]
#[CoversClass(Edge::class)]
#[CoversClass(Origin::class)]
#[CoversClass(RateLimited::class)]
#[CoversClass(Address::class)]
#[CoversClass(NativePolicy::class)]
#[CoversClass(Database::class)]
#[CoversClass(Cloudflare::class)]
#[CoversClass(CrowdSec::class)]
final class FleetTest extends TestCase
{
    private string $path;
    private Fleet $fleet;
    private string $owner;
    private array $history = [];

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/waffy-test-' . bin2hex(random_bytes(12));
        $policy = NativePolicy::initialize($this->path, 100000);
        $this->owner = 'waffy:' . $policy->status()['policy'];
        $this->fleet = new Fleet($this->path);
    }

    protected function tearDown(): void
    {
        unset($this->fleet);
        foreach (glob("$this->path*") as $file) {
            unlink($file);
        }
    }

    private function edge(Response ...$responses): Edge
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Edge(new Cloudflare(str_repeat('a', 32), str_repeat('b', 32), 'test', new Client(['handler' => $stack])));
    }

    private function response(array $result, array $info = []): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'result' => $result, 'result_info' => $info]));
    }

    public function testOperationSurvivesRestartAndConvergesToLatestWithoutTouchingForeignEntries(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1/24'], 'block');
        $other = ['id' => 'a', 'ip' => '198.51.100.1'];
        $ours = ['id' => 'b', 'ip' => '192.0.2.0/24', 'comment' => $this->owner];
        $done = $this->response(['status' => 'completed']);
        $edge = $this->edge(
            $this->response([$other]), $this->response(['operation_id' => 'op']),
            $this->response(['status' => 'running']), $done,
            $this->response([$other], ['cursors' => ['after' => 'next']]),
            $this->response([$ours]), $this->response(['operation_id' => 'remove']),
            $done, $this->response([$other]),
        );
        $status = $this->fleet->reconcile('edge', $edge);
        self::assertFalse($status['current']);
        self::assertSame('op', $status['operation']);
        $this->fleet = new Fleet($this->path);
        $this->fleet->policy->clearDenyList('clear');
        foreach (['submitted', 'checking', 'submitted', 'checking', 'verified'] as $state) {
            $status = $this->fleet->reconcile('edge', $edge);
            self::assertSame($state, $status['state']);
            self::assertSame($state === 'verified', $status['current']);
        }
        self::assertSame(3, $status['delivered']);
        $requests = array_column($this->history, 'request');
        self::assertSame(['GET', 'POST', 'GET', 'GET', 'GET', 'GET', 'DELETE', 'GET', 'GET'],
            array_map(fn ($request) => $request->getMethod(), $requests));
        self::assertSame([['ip' => '192.0.2.0/24', 'comment' => $this->owner]], json_decode((string) $requests[1]->getBody(), true));
        self::assertSame('{"items":[{"id":"b"}]}', (string) $requests[6]->getBody());
    }

    public function testRateLimitPersistsWithPendingOperation(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        $edge = $this->edge($this->response([]), $this->response(['operation_id' => 'op']),
            new Response(429, ['Retry-After' => '120']));
        $this->fleet->reconcile('edge', $edge);
        $before = Database::now();
        $this->fleet->reconcile('edge', $edge);
        $state = (new Fleet($this->path))->reconcile('edge', $edge);
        self::assertSame('rate_limited', $state['state']);
        self::assertSame('op', $state['operation']);
        self::assertGreaterThanOrEqual($before + 120000, $state['retry_ms']);
        self::assertCount(3, $this->history);
    }

    public function testOwnershipConflictIsNeverOverwritten(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        $edge = $this->edge($this->response([['id' => 'other', 'ip' => '192.0.2.1']]));
        self::assertSame('ownership_conflict', $this->fleet->reconcile('edge', $edge)['state']);
        self::assertCount(1, $this->history);
    }

    public function testFailedJobClearsOperationAndRequiresAnotherInventory(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        $edge = $this->edge($this->response([]), $this->response(['operation_id' => 'op']),
            $this->response(['status' => 'failed']));
        $this->fleet->reconcile('edge', $edge);
        $status = $this->fleet->reconcile('edge', $edge);
        self::assertSame('operation_failed', $status['state']);
        self::assertSame('', $status['operation']);
        self::assertFalse($status['current']);
    }

    public function testLostResponseReconcilesByReadingBackOwnership(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        $ours = ['id' => 'b', 'ip' => '192.0.2.1', 'comment' => $this->owner];
        $edge = $this->edge($this->response([]), new Response(502), $this->response([$ours]));
        self::assertSame('error', $this->fleet->reconcile('edge', $edge)['state']);
        (new Database($this->path))->run('UPDATE destinations SET retry_at=0');
        self::assertTrue($this->fleet->reconcile('edge', $edge)['current']);
        self::assertCount(3, $this->history);
    }

    public function testNewRevisionInvalidatesCurrentStatusImmediately(): void
    {
        $edge = $this->edge($this->response([]));
        self::assertTrue($this->fleet->reconcile('edge', $edge)['current']);
        $this->fleet->policy->blockMany(['2001:db8::1'], 'new');
        self::assertFalse($this->fleet->status('edge')['current']);
        self::assertSame(1, $this->fleet->status('edge')['delivered']);
    }

    public function testExpiryMakesAnUnchangedRevisionPendingAndRemovesOnlyTheExpiredItem(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'temporary', 30);
        $row = ['id' => 'old', 'ip' => '192.0.2.1', 'comment' => $this->owner];
        $edge = $this->edge($this->response([$row]), $this->response([$row]), $this->response(['operation_id' => 'op']));
        self::assertTrue($this->fleet->reconcile('edge', $edge)['current']);
        $db = new Database($this->path);
        $db->run('UPDATE entries SET expires_at=1');
        $db->run('UPDATE destinations SET expires_at=1');
        self::assertFalse($this->fleet->status('edge')['current']);
        $result = $this->fleet->reconcile('edge', $edge);
        self::assertSame('submitted', $result['state']);
        self::assertSame(2, $result['desired']);
        self::assertSame('DELETE', $this->history[2]['request']->getMethod());
    }

    public function testTargetCannotBeRepointedWithAnOperationInFlight(): void
    {
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        $edge = $this->edge($this->response([]), $this->response(['operation_id' => 'op']));
        $this->fleet->reconcile('edge', $edge);
        $changed = new Edge(new Cloudflare(str_repeat('a', 32), str_repeat('c', 32), 'test',
            new Client(['handler' => new MockHandler([])])));
        $this->expectExceptionMessage('Destination identity changed.');
        $this->fleet->reconcile('edge', $changed);
    }

    public function testWorkerCliPersistsDeliveryAndExposesFreshnessWithoutCredentials(): void
    {
        $config = "$this->path.php";
        file_put_contents($config, <<<'PHP'
            <?php
            use GuzzleHttp\Client;
            use GuzzleHttp\Handler\MockHandler;
            use GuzzleHttp\Psr7\Response;
            use Turbo124\Waffy\Cloudflare;
            use Turbo124\Waffy\Fleet\Edge;
            return ['edge' => static fn () => new Edge(new Cloudflare(
                str_repeat('a', 32), str_repeat('b', 32), 'never-print-this',
                new Client(['handler' => new MockHandler([new Response(200, [], '{"success":true,"result":[]}')])])
            ))];
            PHP);
        $run = fn (string $command) => new Symfony\Component\Process\Process([
            PHP_BINARY, __DIR__ . '/../bin/waffy-fleet', $command, $this->path, $config, 'edge',
        ]);
        $sync = $run('sync')->mustRun()->getOutput();
        self::assertStringNotContainsString('never-print-this', $sync);
        self::assertTrue(json_decode($sync, true)['current']);
        $this->fleet->policy->blockMany(['192.0.2.1'], 'new');
        self::assertSame(2, $run('status')->run());
        self::assertStringContainsString('waffy_fleet_current{target="edge"} 0', $run('metrics')->mustRun()->getOutput());
    }

    public function testMismatchedNginxVersionCannotPassEvenWithMatchingLapi(): void
    {
        $reader = new MockHandler([new Response(200, [], json_encode([[
            'value' => '192.0.2.1', 'origin' => 'waffy', 'scenario' => 'waffy/ip-ban',
            'type' => 'ban', 'duration' => '4h0m0s',
        ]]))]);
        $api = new CrowdSec('http://127.0.0.1:8080', 'machine', 'test', client: new Client(['handler' => $reader]));
        $status = ['active' => 1, 'ready' => true, 'shadow' => false];
        $monitor = new MockHandler([
            new Response(200, [], json_encode($status + ['version' => 'a'])),
            new Response(200, [], json_encode($status + ['version' => 'b', 'remaining' => [14400]])),
        ]);
        $target = new Origin($api, 'test', 'http://127.0.0.1:9000', new Client(['handler' => $monitor]));
        $this->fleet->policy->blockMany(['192.0.2.1'], 'ban');
        self::assertSame('waiting', $this->fleet->reconcile('west', $target)['state']);
        self::assertFalse($this->fleet->status('west')['current']);
    }
}
