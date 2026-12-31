<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\Njs;
use Turbo124\Waffy\SocketDenyList;

#[RequiresPhpExtension('curl')]
#[CoversClass(Njs::class)]
#[CoversClass(SocketDenyList::class)]
#[CoversClass(Address::class)]
final class NjsTest extends TestCase
{
    private function disconnected(): Njs
    {
        return new Njs(sys_get_temp_dir() . '/waffy-' . bin2hex(random_bytes(8)) . '.sock');
    }

    public function testUnixSocketIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Njs('http://localhost');
    }

    public function testUnavailableSocketThrows(): void
    {
        $this->expectExceptionMessage('njs socket request failed');
        $this->disconnected()->addDeny('192.0.2.1');
    }

    public function testValidatesWholeBatchBeforeConnecting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->disconnected()->addMany(['192.0.2.1', '::/129']);
    }

    public function testRejectsZeroTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->disconnected()->addDeny('::1', 0);
    }

    public function testEmptySnapshotMustBeExplicit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->disconnected()->replaceDenyList([]);
    }
}
