<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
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
        $this->app->bind(CrowdSec::class, static fn () => new CrowdSec(
            $config->string('waffy.crowdsec_url'),
            $config->string('waffy.crowdsec_machine'),
            $config->string('waffy.crowdsec_password'),
            $config->integer('waffy.crowdsec_seconds'),
        ));
        $this->app->bind(Njs::class, static fn () => new Njs($config->string('waffy.njs_socket')));
        $this->app->bind(Native::class, static fn () => new Native($config->string('waffy.native_socket')));
        $this->app->bind(Fleet::class, static fn () => new Fleet($config->string('waffy.fleet_path')));
        $this->app->bind(NativePolicy::class, static fn () => new NativePolicy($config->string('waffy.policy_path')));
        $this->app->bind(ManagedNative::class, static fn (Container $app) => new ManagedNative(
            $app->make(NativePolicy::class), $app->make(Native::class)
        ));
        $this->app->bind(Waffy::class, static function (Container $app) use ($config): Waffy {
            $driver = $config->string('waffy.driver');
            if ($driver === 'cloudflare') {
                return new Waffy(cloudflare: $app->make(Cloudflare::class));
            }
            if ($driver !== 'nginx' && $driver !== 'both') {
                throw new InvalidArgumentException('Expected nginx, cloudflare or both for WAFFY_DRIVER.');
            }

            $nginx = match ($config->string('waffy.nginx_driver')) {
                'file' => $app->make(Deny::class),
                'njs' => $app->make(Njs::class),
                'native' => $app->make(Native::class),
                'crowdsec' => $app->make(CrowdSec::class),
                'managed' => $app->make(ManagedNative::class),
                default => throw new InvalidArgumentException('Expected file, njs, native, managed or crowdsec for WAFFY_NGINX_DRIVER.'),
            };

            return new Waffy($nginx, $driver === 'both' ? $app->make(Cloudflare::class) : null);
        });
    }

    public function boot(): void
    {
        $this->publishes([self::CONFIG => config_path('waffy.php')], 'waffy-config');
    }
}
