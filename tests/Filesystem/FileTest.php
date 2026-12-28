<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\Deny;

#[CoversClass(Deny::class)]
#[CoversClass(Address::class)]
final class FileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'waffy');
    }

    protected function tearDown(): void
    {
        foreach ([$this->path, $this->path . '.lock'] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testNormalizesDeduplicatesAndRemovesLastEntry(): void
    {
        unlink($this->path);
        $deny = (new Deny())->setDenyPath($this->path);
        self::assertSame([], $deny->getDenyList());
        $deny->addDeny('192.0.2.1');
        $deny->addDeny('192.0.2.1/32');
        $deny->addDeny('2001:0DB8:0::1/64');
        $deny->addDeny('2001:db8::/64');
        self::assertSame(["deny 192.0.2.1;\n", "deny 2001:db8::/64;\n"], $deny->getDenyList());
        $deny->removeDeny('192.0.2.1');
        $deny->removeDeny('192.0.2.1');
        self::assertSame("deny 2001:db8::/64;\n", file_get_contents($this->path));
        self::assertTrue($deny->removeDeny('2001:db8::/64'));
        self::assertSame('', file_get_contents($this->path));
        self::assertTrue($deny->clearDenyList());
    }

    public function testValidation(): void
    {
        $deny = new Deny($this->path);
        self::assertTrue($deny->isValidIp('::1'));
        self::assertTrue($deny->isValidCidr('192.0.2.1/24'));
        self::assertFalse($deny->isValidCidr('192.0.2.1'));
        foreach (['::/129', '192.0.2.1/33', '::/1e2', '::/-1', '::/2.5', '::/1/2', "::/1\n"] as $value) {
            self::assertFalse($deny->isValidCidr($value));
        }
        $this->expectException(InvalidArgumentException::class);
        $deny->addDeny('192.0.2.1; deny all');
    }

    public function testDropFormatAndRollback(): void
    {
        $calls = 0;
        $deny = new Deny($this->path, true, static function () use (&$calls) {
            if (++$calls > 1) {
                throw new RuntimeException('reload failed');
            }
        });
        $deny->addDeny('192.0.2.33/24');
        $deny->addDeny('192.0.2.0/24');
        self::assertSame(1, $calls);
        $this->expectExceptionMessage('reload failed');
        try {
            $deny->clearDenyList();
        } finally {
            self::assertSame("192.0.2.0/24 1;\n", file_get_contents($this->path));
        }
    }

    public function testRefusesUnmanagedConfiguration(): void
    {
        file_put_contents($this->path, 'allow all;');
        $this->expectException(RuntimeException::class);
        (new Deny($this->path))->clearDenyList();
    }
}
