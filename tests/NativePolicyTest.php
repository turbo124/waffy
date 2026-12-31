<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\NativePolicy;

#[CoversNothing]
#[RequiresPhpExtension('pdo_sqlite')]
final class NativePolicyTest extends TestCase
{
    private string $dir;
    private string $path;
    private NativePolicy $policy;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/waffy-store-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/policy.sqlite';
        $this->policy = NativePolicy::initialize($this->path, 16);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function db(): PDO
    {
        return new PDO('sqlite:' . $this->path);
    }

    public function testCanonicalRetryNeverRenewsOrResurrectsAnEntry(): void
    {
        $first = $this->policy->blockMany(['192.0.2.5/24', '::1', '::1/128'], 'a', 60, 'ops', 'test');
        self::assertSame(60000, $first['expiresAt'] - $first['acceptedAt']);
        $this->policy->unblockMany(['::1'], 'b');
        $retry = (new NativePolicy($this->path))->blockMany(['::1', '192.0.2.0/24'], 'a', 60, 'ops', 'test');
        self::assertSame($first, $retry);
        self::assertSame(3, $this->policy->status()['revision']);
        self::assertTrue($this->policy->status()['pending']);
        self::assertSame(0, $this->policy->status()['delivered']);
        self::assertSame(['c0000200/24'], $this->db()->query('SELECT network FROM entries')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['ops', 'test'], $this->db()->query("SELECT actor,reason FROM changes WHERE request_id='a'")->fetch(PDO::FETCH_NUM));

        $this->expectExceptionCode(409);
        $this->policy->blockMany(['192.0.2.0/24'], 'a');
    }

    public function testCapacityRejectionRollsBackEntireReplacementAndReceipt(): void
    {
        $this->policy->blockMany(['::1'], 'initial');
        $before = $this->policy->status();
        try {
            $this->policy->replaceDenyList(array_map(static fn ($i) => "192.0.2.$i", range(1, 17)), 'replace');
            self::fail('Expected capacity rejection');
        } catch (RuntimeException $error) {
            self::assertSame(507, $error->getCode());
        }
        self::assertSame($before, $this->policy->status());
        self::assertSame(2, $this->db()->query('SELECT version FROM entries')->fetchColumn());
        self::assertSame(3, $this->policy->replaceDenyList(['192.0.2.1'], 'replace')['revision']);
        self::assertSame(4, $this->policy->clearDenyList('clear')['revision']);
        self::assertSame(0, $this->db()->query('SELECT count(*) FROM entries')->fetchColumn());
    }

    public function testExpiredEntryIsPrunedButRenewalSurvives(): void
    {
        $this->policy->blockMany(['::1', '192.0.2.2'], 'first', 1);
        $renewal = $this->policy->blockMany(['::1'], 'renew', 3600);
        usleep(1100000);
        $this->policy->unblockMany(['192.0.2.99'], 'cleanup');
        self::assertSame([[$renewal['revision'], $renewal['expiresAt']]],
            $this->db()->query('SELECT version,expires_at FROM entries')->fetchAll(PDO::FETCH_NUM));
    }

    public function testInitializationIsExclusiveAndMissingFilesNeverBecomeEmptyPolicies(): void
    {
        try {
            NativePolicy::initialize($this->path);
            self::fail('Cannot reinitialize a policy');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('exclusively', $error->getMessage());
        }
        unlink($this->path);
        try {
            $this->policy->status();
            self::fail('Expected a missing database failure');
        } catch (RuntimeException $error) {
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testConcurrentCliWritersSerializeAndDeduplicate(): void
    {
        $jobs = [];
        foreach ([1, 2, 3, 4, 3, 2] as $key) {
            $job = new Process([PHP_BINARY, __DIR__.'/../bin/waffy-policy', 'block', $this->path, "op$key", "192.0.2.$key"]);
            $job->start();
            $jobs[] = $job;
        }
        foreach ($jobs as $job) {
            self::assertSame(0, $job->wait(), $job->getErrorOutput());
        }
        self::assertSame(5, $this->policy->status()['revision']);
        self::assertSame(4, $this->db()->query('SELECT count(*) FROM entries')->fetchColumn());
    }

    public function testInvalidBatchLeavesNoReceipt(): void
    {
        try {
            $this->policy->blockMany(['::1', 'bad'], 'invalid');
            self::fail('Invalid addresses must be rejected');
        } catch (InvalidArgumentException $error) {
            self::assertSame(1, $this->policy->status()['revision']);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->policy->replaceDenyList([], 'empty');
    }

    public function testSocketCleanupRefusesLiveListenersAndRegularFiles(): void
    {
        $command = [PHP_BINARY, __DIR__.'/../bin/waffy-policy', 'prepare-socket'];
        self::assertNotSame(0, (new Process([...$command, $this->path]))->run());
        self::assertFileExists($this->path);
        $path = $this->dir.'/native.sock';
        $listener = stream_socket_server('unix://'.$path);
        self::assertNotSame(0, (new Process([...$command, $path]))->run());
        self::assertFileExists($path);
        fclose($listener);
        self::assertSame(0, (new Process([...$command, $path]))->run());
        clearstatcache();
        self::assertFileDoesNotExist($path);
    }
}
