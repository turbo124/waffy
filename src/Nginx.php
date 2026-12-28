<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use Symfony\Component\Process\Process;

class Nginx
{
    public static function test(string $nginx_path = '/usr/sbin/nginx', bool $sudo = true): bool
    {
        (new Process([...($sudo ? ['sudo', '-n'] : []), $nginx_path, '-t']))->mustRun();

        return true;
    }

    public static function reload(string $nginx_path = '/usr/sbin/nginx', bool $sudo = true): bool
    {
        self::test($nginx_path, $sudo);
        (new Process([...($sudo ? ['sudo', '-n'] : []), $nginx_path, '-s', 'reload']))->mustRun();

        return true;
    }
}
