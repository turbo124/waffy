<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Turbo124\Waffy\Nginx;

#[CoversClass(Nginx::class)]
final class NginxTest extends TestCase
{
    public function testReloadUsesConfiguredBinaryAndStopsOnTestFailure(): void
    {
        $binary = tempnam(sys_get_temp_dir(), 'waffy');
        try {
            chmod($binary, 0700);
            file_put_contents($binary, '#!/bin/sh' . "\n" . 'echo "$*" >> "$0.log"' . "\n");
            self::assertTrue(Nginx::reload($binary, false));
            self::assertSame("-t\n-s reload\n", file_get_contents("$binary.log"));

            file_put_contents($binary, "exit 1\n", FILE_APPEND);
            $this->expectException(ProcessFailedException::class);
            Nginx::reload($binary, false);
        } finally {
            unlink($binary);
            $log = file_get_contents("$binary.log");
            unlink("$binary.log");
            self::assertSame("-t\n-s reload\n-t\n", $log);
        }
    }
}
