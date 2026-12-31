<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require __DIR__ . '/qualification.php';

$source = realpath((string) getenv('WAFFY_CROWDSEC_LUA_LIB'));
if (!$source || !is_file(dirname($source) . '/bin/waffy-bouncer')) {
    throw new RuntimeException('Expected the modified bouncer.');
}

$lab = new CrowdSecLab();
try {
    $dir = $lab->dir;
    $runtime = CrowdSecLab::NGINX;
    $package = "$dir/source";
    $install = "$dir/install";
    mkdir($install, 0755);
    mkdir($package, 0755);
    $fs = new Filesystem();
    foreach (['lib', 'templates', 'bin'] as $part) {
        $fs->copyDirectory(dirname($source) . "/$part", "$package/$part");
    }
    copy(dirname($source) . '/LICENSE', "$package/LICENSE");
    $run = static function (array $args, bool $fail = false) use ($dir, $package, $runtime): string {
        $p = new Process(['python3', "$package/bin/waffy-bouncer", ...$args], $dir,
            ['LD_LIBRARY_PATH' => "$runtime/usr/lib/x86_64-linux-gnu"]);
        $p->setTimeout(100);
        if (($p->run() === 0) === $fail) {
            throw new RuntimeException('Unexpected deploy result ' . $p->getErrorOutput());
        }
        return trim($p->getOutput());
    };
    $args = ['--nginx', "$runtime/usr/sbin/nginx", '--prefix', $dir, '--config', "$dir/nginx.conf", '--port', $lab->port, '--timeout', 5];
    foreach (['1.0.0', '1.0.1', '1.0.2'] as $version) {
        file_put_contents("$package/lib/plugins/crowdsec/release.lua", "return \"$version\"\n");
        if ($version === '1.0.2') {
            file_put_contents("$package/lib/crowdsec.lua", "error('lab initialization failure')\n");
        }
        $tar = "$dir/$version.tgz";
        $run(['build', $tar]);
        $run(['build', "$tar.copy"]);
        $sha = hash_file('sha256', $tar);
        if (hash_file('sha256', "$tar.copy") !== $sha) {
            throw new RuntimeException('Non-reproducible bundle.');
        }
        $run(['stage', $install, $tar, 'invalid'], true);
        $run(['stage', $install, $tar, $sha]);
    }
    $run(['bootstrap', $install, '1.0.0']);
    putenv("WAFFY_CROWDSEC_LUA_LIB=$install/current/lib");
    $lab->setup();
    $lab->client()->addDeny('127.0.0.3');
    $lab->startNginx();
    published($lab, 1);
    foreach ([['activate', '1.0.1', false, '1.0.1'], ['rollback', '', false, '1.0.0'],
        ['activate', '1.0.2', true, '1.0.0']] as [$action, $version, $fail, $expected]) {
        $run([...array_filter([$action, $install, $version]), ...$args], $fail);
        if (readlink("$install/current") !== $expected || published($lab, 1)['release'] !== $expected) {
            throw new RuntimeException('Unexpected release after deployment.');
        }
        expectStatus($lab, '127.0.0.3', 403);
        expectStatus($lab, '127.0.0.1', 200);
        evidence(compact('action', 'version', 'fail', 'expected'));
    }
} finally {
    $lab->close();
}
