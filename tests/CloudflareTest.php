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
use Turbo124\Waffy\Deny;
use Turbo124\Waffy\Waffy;

#[CoversClass(Cloudflare::class)]
#[CoversClass(Waffy::class)]
#[CoversClass(Deny::class)]
#[CoversClass(Address::class)]
final class CloudflareTest extends TestCase
{
    private array $history = [];

    private function client(Response ...$responses): Cloudflare
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));

        return new Cloudflare(str_repeat('a', 32), str_repeat('b', 32), 'test', new Client(['handler' => $handler]));
    }

    private function response(array $result, array $info = []): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'result' => $result, 'result_info' => $info]));
    }

    public function testBothBackendsAndPaginatedExactRemoval(): void
    {
        $queued = $this->response(['operation_id' => 'op']);
        $done = $this->response(['status' => 'completed']);
        $cloud = $this->client(
            $queued, $this->response(['status' => 'running']), $done,
            $this->response([['ip' => '192.0.2.10', 'id' => 'other']], ['cursors' => ['after' => 'next']]),
            $this->response([['ip' => '192.0.2.1/32', 'id' => 'match']]),
            $queued, $done, $queued, $done
        );
        $path = tempnam(sys_get_temp_dir(), 'waffy');
        $waffy = new Waffy(new Deny($path), $cloud);
        try {
            $waffy->addDeny('192.0.2.1');
            self::assertSame("deny 192.0.2.1;\n", file_get_contents($path));
            $waffy->removeDeny('192.0.2.1');
            self::assertSame('', file_get_contents($path));
            $waffy->clearDenyList();
        } finally {
            unlink($path);
            unlink("$path.lock");
        }
        $requests = array_column($this->history, 'request');
        self::assertSame('Bearer test', $requests[0]->getHeaderLine('Authorization'));
        self::assertSame('POST', $requests[0]->getMethod());
        self::assertSame('[{"ip":"192.0.2.1"}]', (string) $requests[0]->getBody());
        self::assertStringEndsWith('/rules/lists/bulk_operations/op', (string) $requests[1]->getUri());
        self::assertSame('cursor=next', $requests[4]->getUri()->getQuery());
        self::assertSame('DELETE', $requests[5]->getMethod());
        self::assertSame('{"items":[{"id":"match"}]}', (string) $requests[5]->getBody());
        self::assertSame('PUT', $requests[7]->getMethod());
        self::assertSame('[]', (string) $requests[7]->getBody());
    }

    public function testRejectsUnsupportedPrefixesBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->addDeny('::/11');
    }

    public function testLiveCheckOnlyAcceptsAnUnusedEmptyTestList(): void
    {
        $list = ['id' => str_repeat('b', 32), 'name' => 'waffy_qualification', 'kind' => 'ip',
            'num_items' => 0, 'num_referencing_filters' => 0];
        $client = $this->client(
            $this->response(['num_referencing_filters' => 1] + $list),
            $this->response($list), $this->response([['id' => 'x', 'ip' => '192.0.2.1']]),
            $this->response($list), $this->response([]),
        );
        self::assertFalse($client->isUnusedIpList('waffy_qualification'));
        self::assertFalse($client->isUnusedIpList('waffy_qualification'));
        self::assertTrue($client->isUnusedIpList('waffy_qualification'));
        foreach ($this->history as $request) {
            self::assertSame('GET', $request['request']->getMethod());
        }
    }

    public function testFailedOperation(): void
    {
        $this->expectExceptionMessage('operation op failed');
        $this->client($this->response(['operation_id' => 'op']), $this->response(['status' => 'failed']))
            ->addDeny('2001:db8::1');
    }

    public function testHttpError(): void
    {
        $this->expectExceptionMessage('HTTP 403');
        $this->client(new Response(403))->getDenyList();
    }
}
