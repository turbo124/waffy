<?php

declare(strict_types=1);

namespace WaffyLab;

use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;
use Turbo124\Waffy\Native;
use Turbo124\Waffy\Njs;
use Turbo124\Waffy\SocketDenyList;

/** Private test instance. Never reuse the interactive demo's socket or data. */
final class Lab
{
    public readonly string $dir;
    public readonly int $port;
    public readonly SocketDenyList $client;
    private Process $server;

    public function __construct(
        private int $limit = 4096,
        private bool $volatile = false,
        public readonly bool $native = false,
        public ?string $policy = null,
        private readonly bool $singleProcess = false,
    ) {
        $this->dir = sys_get_temp_dir() . '/waffy-' . bin2hex(random_bytes(8));
        if (!mkdir($this->dir, 0700)) {
            throw new RuntimeException('Cannot create a private test directory.');
        }
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) explode(':', stream_socket_get_name($listener, false))[1];
        fclose($listener);
        $socket = $this->dir . '/waffy.sock';
        $this->client = $native ? new Native($socket) : new Njs($socket);
    }

    public function start(bool $benchmark = false, bool $compare = false): void
    {
        $command = [__DIR__ . '/run'];
        if ($benchmark) {
            $command[] = '--benchmark';
        }
        if ($compare) {
            $command[] = '--compare';
        }
        $this->server = new Process($command, __DIR__, [
            'WAFFY_LAB_POLICY' => $this->policy ?? '',
            'WAFFY_LAB_SINGLE' => $this->singleProcess ? '1' : '0',
            'WAFFY_LAB_DRIVER' => $this->native ? 'native' : 'njs',
            'WAFFY_LAB_LIMIT' => (string) $this->limit,
            'WAFFY_LAB_DIR' => $this->dir,
            'WAFFY_BENCH_VOLATILE' => $this->volatile ? '1' : '0',
            'WAFFY_LAB_PORT' => (string) $this->port,
        ]);
        $this->server->setTimeout(null);
        $this->server->start();
        for ($i = 0; $i < 3000 && $this->server->isRunning(); ++$i) {
            usleep(20000);
            if (file_exists($this->dir . '/waffy.sock')) {
                try {
                    $this->client->status();
                    return;
                } catch (RuntimeException) {
                    // The master binds the socket before starting workers.
                }
            }
        }
        throw new RuntimeException('Nginx lab startup failed: ' . $this->errors());
    }

    public function reload(): void
    {
        $this->server->signal(1); // SIGHUP retains the master's shared zone.
    }

    /** SIGKILL only the isolated single-process instance owned by this test. */
    public function crash(): void
    {
        if (!$this->singleProcess || !$this->server->isRunning()) {
            throw new RuntimeException('Crash tests require a running single-process lab.');
        }
        $this->server->signal(9);
        $this->server->wait();
        clearstatcache();
    }

    public function errors(): string
    {
        return $this->server->getErrorOutput();
    }

    public function stop(): void
    {
        if (isset($this->server) && $this->server->isRunning()) {
            $this->server->signal(3); // SIGQUIT allows njs to save state.
            $this->server->wait();
        }
        clearstatcache();
    }

    public function close(): void
    {
        $this->stop();
        (new Filesystem())->deleteDirectory($this->dir);
    }
}
