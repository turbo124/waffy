<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\Native;
use Turbo124\Waffy\SocketDenyList;
use Turbo124\Waffy\Waffy;

#[RequiresPhpExtension('curl')]
#[CoversClass(Native::class)]
#[CoversClass(SocketDenyList::class)]
#[CoversClass(Address::class)]
#[CoversClass(Waffy::class)]
final class NativeClientTest extends TestCase
{
    public function testRejectsNonSocketEndpoint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Native('https://localhost');
    }

    public function testReportsNativeSocketErrorsThroughWaffy(): void
    {
        $client = new Native(sys_get_temp_dir() . '/waffy-' . bin2hex(random_bytes(8)) . '.sock');
        $this->expectExceptionMessage('native socket request failed');
        (new Waffy($client))->addDeny('::1');
    }

    public function testRejectsOversizedIncrementBeforeConnecting(): void
    {
        $client = new Native('/unused.sock');
        $this->expectExceptionMessage('4096 unique entries');
        $client->addMany(array_map(static fn ($i) => long2ip(0x0a000000 + $i), range(0, 4096)));
    }
}
