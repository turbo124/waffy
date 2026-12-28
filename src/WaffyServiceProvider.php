<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use Illuminate\Config\Repository;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class WaffyServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../config/waffy.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'waffy');

        $config = $this->app->make(Repository::class);
        $this->app->bind(Deny::class, static fn () => new Deny(
            $config->string('waffy.path'),
            $config->boolean('waffy.drop'),
            $config->boolean('waffy.reload')
                ? static fn () => Nginx::reload($config->string('waffy.binary'), $config->boolean('waffy.sudo'))
                : null,
        ));
        $this->app->bind(Cloudflare::class, static fn () => new Cloudflare(
            $config->string('waffy.account_id'),
            $config->string('waffy.list_id'),
            $config->string('waffy.token'),
        ));
        $this->app->bind(Waffy::class, static fn () => match ($config->string('waffy.driver')) {
            'nginx' => new Waffy(app(Deny::class)),
            'cloudflare' => new Waffy(cloudflare: app(Cloudflare::class)),
            'both' => new Waffy(app(Deny::class), app(Cloudflare::class)),
            default => throw new InvalidArgumentException('Expected nginx, cloudflare or both for WAFFY_DRIVER.'),
        });
    }

    public function boot(): void
    {
        $this->publishes([self::CONFIG => config_path('waffy.php')], 'waffy-config');
    }
}
