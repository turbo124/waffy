<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\CrowdSec;
use Turbo124\Waffy\Waffy;

#[CoversClass(CrowdSec::class)]
#[CoversClass(Address::class)]
#[CoversClass(Waffy::class)]
final class CrowdSecTest extends TestCase
{
    private array $history = [];

    private function client(Response ...$responses): CrowdSec
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CrowdSec('http://127.0.0.1:8080', 'test', 'secret', 90, new Client(['handler' => $stack]));
    }

    private function ok(array $data): Response
    {
        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testBulkImportNormalizesAndChecksTheEntireBatchBeforeWriting(): void
    {
        $client = $this->client(
            $this->ok(['token' => 'bearer']),
            $this->ok(['results' => []]),
            $this->ok(['17']),
        );
        self::assertTrue($client->addMany(['192.0.2.3/24', '192.0.2.0/24', '2001:0db8::1/128']));
        $requests = array_column($this->history, 'request');
        self::assertCount(3, $requests);
        self::assertSame('/v1/watchers/login', $requests[0]->getUri()->getPath());
        self::assertSame('/v1/allowlists/check', $requests[1]->getUri()->getPath());
        self::assertSame(['targets' => ['192.0.2.0/24', '2001:db8::1']], json_decode((string) $requests[1]->getBody(), true));
        self::assertSame('/v1/alerts', $requests[2]->getUri()->getPath());
        self::assertSame('Bearer bearer', $requests[2]->getHeaderLine('Authorization'));
        $decisions = json_decode((string) $requests[2]->getBody(), true)[0]['decisions'];
        self::assertSame(['Range', 'Ip'], array_column($decisions, 'scope'));
        self::assertSame(['90s', '90s'], array_column($decisions, 'duration'));
        self::assertSame(['192.0.2.0/24', '2001:db8::1'], array_column($decisions, 'value'));
        foreach ($this->history as $entry) {
            self::assertFalse($entry['options']['allow_redirects']);
            self::assertSame('', $entry['options']['proxy']);
        }
    }

    public function testDeleteOnlyExpiresExactOwnedDecisionsAndClearKeepsOwnershipFilter(): void
    {
        $client = new Waffy($this->client(
            $this->ok(['token' => 'first']),
            new Response(401),
            $this->ok(['token' => 'second']),
            $this->ok(['nbDeleted' => '0']),
            $this->ok(['nbDeleted' => '3']),
        ));
        self::assertTrue($client->removeDeny('192.0.2.3/24'));
        self::assertTrue($client->clearDenyList());
        $requests = array_column($this->history, 'request');
        self::assertSame('Bearer second', $requests[3]->getHeaderLine('Authorization'));
        self::assertSame('DELETE', $requests[3]->getMethod());
        self::assertSame('/v1/decisions', $requests[3]->getUri()->getPath());
        parse_str($requests[3]->getUri()->getQuery(), $remove);
        parse_str($requests[4]->getUri()->getQuery(), $clear);
        self::assertSame(['origin' => 'waffy', 'scenario' => 'waffy/ip-ban', 'type' => 'ban'], $clear);
        self::assertSame($clear + ['value' => '192.0.2.0/24'], $remove);
    }

    public function testAllowlistedMemberPreventsAnyWrite(): void
    {
        $client = $this->client(
            $this->ok(['token' => 'token']),
            $this->ok(['results' => [['target' => '192.0.2.2']]]),
        );
        $this->expectExceptionMessage('allowlisted');
        $client->addMany(['192.0.2.1', '192.0.2.2']);
    }

    public function testRejectsInvalidBatchBeforeLogin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->addMany(['192.0.2.1', 'broken']);
    }

    public function testMissingAcknowledgementIsAFailure(): void
    {
        $client = $this->client($this->ok(['token' => 'token']), $this->ok(['results' => null]), $this->ok([]));
        $this->expectExceptionMessage('did not acknowledge');
        $client->addDeny('192.0.2.1');
    }

    public function testNoAutomaticReplayAfterServerErrors(): void
    {
        $client = $this->client($this->ok(['token' => 'token']), $this->ok(['results' => []]), new Response(503));
        $this->expectExceptionMessage('HTTP 503');
        $client->addDeny('192.0.2.1');
    }

    public function testLoginFailureDoesNotExposeResponseOrCredentials(): void
    {
        $client = $this->client(new Response(401, [], 'secret'));
        $this->expectExceptionMessage('CrowdSec watchers/login returned HTTP 401.');
        $client->clearDenyList();
    }

    public static function invalidConfigs(): iterable
    {
        yield ['http://example.org', 'machine', 'secret', 60];
        yield ['http://127.0.0.1:8080@external', 'machine', 'secret', 60];
        yield ['http://127.0.0.1:8080', '', 'secret', 60];
        yield ['http://[::1]', 'machine', '', 60];
        yield ['http://[::1]', 'machine', 'secret', 0];
    }

    #[DataProvider('invalidConfigs')]
    public function testRefusesUnsafeOrIncompleteConfiguration(string $url, string $user, string $password, int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CrowdSec($url, $user, $password, $seconds);
    }
}
