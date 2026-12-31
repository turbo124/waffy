<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\Native;
use Turbo124\Waffy\NativePolicy;
use Turbo124\Waffy\Policy\Database;
use Turbo124\Waffy\Waffy;
use Turbo124\Waffy\WaffyServiceProvider;
use WaffyLab\Lab;

require_once __DIR__.'/../njs/Lab.php';

#[CoversNothing]
final class RecoveryTest extends TestCase
{
    private Lab $lab;
    private string $path;
    private NativePolicy $policy;
    private Native $client;
    private ?Process $watcher = null;

    private function startLab(int $capacity = 4096, bool $single = false): void
    {
        $this->lab = new Lab(limit: $capacity, native: true, singleProcess: $single);
        $this->path = $this->lab->dir . '/policy.sqlite';
        $this->policy = NativePolicy::initialize($this->path, $capacity);
        $this->lab->policy = $this->policy->status()['policy'];
        $this->client = $this->lab->client;
        $this->lab->start();
    }

    protected function tearDown(): void
    {
        $this->watcher?->stop();
        $this->lab->close();
    }

    private function probe(int $expected, string $host = '127.0.0.1'): void
    {
        $curl = curl_init("http://$host:{$this->lab->port}/");
        curl_setopt_array($curl, [CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 2, CURLOPT_RETURNTRANSFER => true]);
        curl_exec($curl);
        self::assertSame($expected, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $this->lab->errors());
    }

    private function health(int $expected): void
    {
        $curl = curl_init('http://localhost/v1/health');
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '', CURLOPT_UNIX_SOCKET_PATH => $this->lab->dir.'/waffy.sock',
            CURLOPT_TIMEOUT => 2, CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_exec($curl);
        self::assertSame($expected, curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
    }

    private function watch(): void
    {
        $this->watcher = new Process([PHP_BINARY, __DIR__.'/../../bin/waffy-policy',
            'watch', $this->path, $this->lab->dir.'/waffy.sock']);
        $this->watcher->setTimeout(null);
        $this->watcher->start();
    }

    private function waitForRevision(int $wanted): void
    {
        for ($i = 0; $i < 200 && $this->watcher->isRunning(); ++$i) {
            $status = $this->client->status();
            if ($status['ready'] && $status['revision'] === $wanted && !$this->policy->status()['pending']) {
                self::assertTrue($this->watcher->isRunning());
                return;
            }
            usleep(50000);
        }
        self::fail('Watcher did not converge. '.$this->watcher->getErrorOutput());
    }

    private function conflict(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected policy conflict');
        } catch (RuntimeException $error) {
            self::assertSame(409, $error->getCode(), $error->getMessage());
        }
    }

    public function testEmptyPolicyMustBeExplicitAndManagedZoneRejectsDirectWrites(): void
    {
        $this->startLab();
        $this->probe(503);
        $this->health(503);
        self::assertFalse($this->client->status()['ready']);
        $this->conflict(fn () => $this->client->addDeny('127.0.0.1'));
        $this->conflict(fn () => $this->client->clearDenyList());
        $other = NativePolicy::initialize($this->lab->dir.'/other.sqlite');
        $this->conflict(fn () => $other->reconcile($this->client));
        $this->probe(503);
        self::assertSame(1, $this->policy->reconcile($this->client)['revision']);
        $this->health(200);
        $this->probe(200);
        $this->policy->blockMany(['127.0.0.1'], 'deny');
        $this->policy->reconcile($this->client);
        $this->conflict(fn () => $this->client->removeDeny('127.0.0.1'));
        $this->probe(403);
        $this->policy->clearDenyList('clear');
        $this->policy->reconcile($this->client);
        $this->probe(200);
    }

    public function testColdSnapshotRestoresMixedDeadlinesAndSkipsExpiredEntries(): void
    {
        $this->startLab();
        $this->policy->blockMany(['192.0.2.2'], 'expire-offline', 1);
        $ttl = $this->policy->blockMany(['127.0.0.1/31'], 'live-ban', 3);
        $this->policy->blockMany(['::1', '198.51.100.1'], 'permanent');
        $this->policy->blockMany(['2001:db8::/53'], 'longer', 60);
        $before = $this->policy->reconcile($this->client);
        $this->probe(403);
        $this->lab->stop();
        usleep(1200000);
        $this->lab->start();
        $this->probe(503);
        $after = $this->policy->reconcile($this->client);
        self::assertSame($before['revision'], $after['revision']);
        self::assertSame(2, $after['expiring']);
        self::assertSame(4, $after['count']);
        $this->probe(403);
        usleep(max(0, $ttl['expiresAt'] - Database::now() + 100) * 1000);
        $this->probe(200);
        $this->probe(403, '[::1]');
        self::assertSame(['198.51.100.1', '2001:db8::/53', '::1'], $this->client->getDenyList());
    }

    public function testWatcherRecoversAbruptTerminationAndAnOfflineUnblock(): void
    {
        $this->startLab(single: true);
        $this->policy->blockMany(['127.0.0.1', '::1'], 'initial');
        $this->watch();
        $this->waitForRevision(2);
        $this->probe(403);
        $this->lab->crash();
        $this->policy->unblockMany(['127.0.0.1'], 'offline');
        self::assertTrue($this->policy->status()['pending']);
        $this->lab->start();
        $this->waitForRevision(3);
        $this->probe(200);
        $this->probe(403, '[::1]');
        // A second cold boot needs replay even when delivered already equals desired.
        $this->lab->crash();
        $this->lab->start();
        $this->waitForRevision(3);
        $this->probe(403, '[::1]');
        $this->watcher->signal(9);
        $this->watcher->wait();
        $this->policy->blockMany(['127.0.0.1'], 'publisher-offline');
        $this->watch();
        $this->waitForRevision(4);
        $this->probe(403);
    }

    public function testUnconfirmedDeliveryIsRetriedWithoutRenewingOrRepublishing(): void
    {
        $this->startLab();
        $this->policy->reconcile($this->client);
        $receipt = $this->policy->blockMany(['127.0.0.1'], 'queued', 60);
        $db = new PDO('sqlite:' . $this->path);
        $db->exec("CREATE TRIGGER lose_ack BEFORE UPDATE OF delivered ON policy
            BEGIN SELECT RAISE(ABORT, 'interrupted after activation'); END");
        try {
            $this->policy->reconcile($this->client);
            self::fail('Expected interrupted receipt');
        } catch (PDOException $error) {
            self::assertStringContainsString('interrupted after activation', $error->getMessage());
        }
        $this->probe(403);
        $published = $this->client->status()['published'];
        self::assertTrue($this->policy->status()['pending']);
        $db->exec('DROP TRIGGER lose_ack');
        self::assertSame($receipt, $this->policy->blockMany(['127.0.0.1'], 'queued', 60));
        self::assertSame($published, $this->policy->reconcile($this->client)['published']);
        self::assertFalse($this->policy->status()['pending']);
    }

    public function testAbandonedUploadCannotSupersedeANewerDelivery(): void
    {
        $this->startLab();
        $this->policy->blockMany(['127.0.0.1'], 'active');
        $this->policy->reconcile($this->client);
        $this->policy->replaceDenyList(['::1'], 'pending');
        $db = new Database($this->path);
        $stale = $db->head();
        $id = $this->client->stagePolicy($stale, fn () => $db->snapshot(Database::now()));
        $this->probe(403);
        $this->probe(200, '[::1]');
        $this->policy->blockMany(['192.0.2.2'], 'newer');
        $this->policy->reconcile($this->client);
        $this->conflict(fn () => $this->client->commitPolicy($stale, $id));
        $this->conflict(fn () => $this->client->stagePolicy($stale, fn () => []));
        self::assertSame(['192.0.2.2', '::1'], $this->client->getDenyList());
    }

    public function testChangesDuringColdRecoverySupersedeTheStagedSnapshot(): void
    {
        $this->startLab(100000);
        $entries = array_map(static fn ($i) => long2ip(0x0a000000 + $i), range(1, 99998));
        $this->policy->replaceDenyList([...$entries, '127.0.0.1', '::1'], 'before');
        $publisher = new Process([PHP_BINARY, __DIR__.'/../../bin/waffy-policy',
            'sync', $this->path, $this->lab->dir.'/waffy.sock']);
        $publisher->start();
        try {
            for ($i = 0; $i < 5000 && $publisher->isRunning(); ++$i) {
                if ($this->client->status()['staged'] > 0) {
                    break;
                }
                usleep(1000);
            }
            self::assertTrue($publisher->isRunning(), $publisher->getErrorOutput());
            $publisher->signal(19); // Pause this test's publisher mid-upload.
            try {
                self::assertGreaterThan(0, $this->client->status()['staged']);
                $this->policy->unblockMany(['127.0.0.1'], 'during');
                $this->probe(503);
            } finally {
                $publisher->signal(18);
            }
            self::assertSame(0, $publisher->wait(), $publisher->getErrorOutput());
            self::assertSame(3, $this->policy->status()['delivered']);
            self::assertSame(99999, $this->client->status()['count']);
            $this->probe(200);
            $this->probe(403, '[::1]');
        } finally {
            $publisher->stop();
        }
    }

    public function testMissingOrIncompleteStoreCannotActivateAnEmptyPolicy(): void
    {
        $this->startLab();
        $this->policy->blockMany(['127.0.0.1'], 'initial');
        $this->policy->reconcile($this->client);
        $backup = $this->policy->backupTo($this->lab->dir.'/backup.sqlite');
        rename($this->path, $this->path.'.offline');
        try {
            $this->policy->reconcile($this->client);
            self::fail('Missing policy was accepted');
        } catch (RuntimeException $error) {
            self::assertFileDoesNotExist($this->path);
        }
        $this->probe(403);
        rename($this->path.'.offline', $this->path);
        $this->lab->stop();
        $this->lab->start();
        $db = new PDO('sqlite:' . $this->path);
        $db->exec('DELETE FROM entries');
        try {
            $this->policy->reconcile($this->client);
            self::fail('Incomplete policy was accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Incomplete', $error->getMessage());
        }
        $this->probe(503);
        $this->health(503);
        $backup->reconcile($this->client);
        $this->probe(403);
        $this->health(200);
    }

    public function testOlderBackupAndDivergentHistoryCannotReplaceRunningPolicy(): void
    {
        $this->startLab();
        $backup = $this->policy->backupTo($this->lab->dir.'/backup.sqlite');
        $this->policy->blockMany(['127.0.0.1'], 'initial');
        $this->policy->reconcile($this->client);
        $this->conflict(fn () => $backup->reconcile($this->client));
        $backup->blockMany(['::1'], 'different');
        $this->conflict(fn () => $backup->reconcile($this->client));
        $backup->blockMany(['192.0.2.1'], 'later');
        $this->conflict(fn () => $backup->reconcile($this->client));
        $this->probe(403);
        $this->probe(200, '[::1]');
    }

    public function testLargeMultichunkPolicyAndLaravelManagedDriver(): void
    {
        $this->startLab();
        $entries = array_map(static fn ($i) => long2ip(0x0a000000 + $i), range(1, 4094));
        $this->policy->replaceDenyList($entries, 'base');
        $this->policy->blockMany(['::1'], 'temp', 60);
        $app = new Application(__DIR__);
        try {
            $app->instance('config', new Repository(['waffy' => [
                'driver' => 'nginx', 'nginx_driver' => 'managed',
                'native_socket' => $this->lab->dir.'/waffy.sock', 'policy_path' => $this->path,
            ]]));
            $app->register(WaffyServiceProvider::class);
            $app->boot();
            $waffy = $app->make(Waffy::class);
            self::assertTrue($waffy->addDeny('127.0.0.1'));
            self::assertSame(4096, $this->client->status()['count']);
            $this->probe(403);
            $this->probe(403, '[::1]');
            self::assertTrue($waffy->removeDeny('127.0.0.1'));
            $this->probe(200);
            self::assertSame(4095, $this->client->status()['count']);
            self::assertFalse($app->make(NativePolicy::class)->status()['pending']);
        } finally {
            $app->flush();
            Application::setInstance(null);
        }
    }
}
