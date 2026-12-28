<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Turbo124\Waffy\Waffy;
use Turbo124\Waffy\WaffyServiceProvider;

#[CoversNothing]
final class LaravelTest extends TestCase
{
    public function testContainerResolvesConfiguredDrivers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'waffy');
        $app = new Application(__DIR__);
        try {
            $app->instance('config', new Repository(['waffy' => [
                'path' => $path, 'driver' => 'nginx', 'reload' => false, 'drop' => false,
                'account_id' => str_repeat('a', 32), 'list_id' => str_repeat('b', 32), 'token' => 'test',
            ]]));
            $app->register(WaffyServiceProvider::class);
            $app->boot();
            $app->make(Waffy::class)->addDeny('::1');
            self::assertSame("deny ::1;\n", file_get_contents($path));
            foreach (['cloudflare', 'both'] as $driver) {
                config(['waffy.driver' => $driver]);
                self::assertInstanceOf(Waffy::class, $app->make(Waffy::class));
            }
        } finally {
            $app->flush();
            Application::setInstance(null);
            unlink($path);
            @unlink("$path.lock");
        }
    }
}
