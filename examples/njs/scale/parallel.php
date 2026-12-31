<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use WaffyLab\Lab;

// Four independent generators to reduce the single PHP event loop's impact on
// throughput. The same Nginx workers serve all routes in each round.
function compareReaders(Lab $lab, int $runs, int $seconds): array
{
    $routes = $lab->native ? ['plain', 'geo', 'njs', ''] : ['plain', 'geo', ''];
    return compareRoutes($lab->dir, $lab->port, $routes, $lab->native ? 'native' : 'njs', $runs, $seconds);
}

function compareRoutes(string $dir, int $port, array $routes, string $backend, int $runs, int $seconds): array
{
    $results = [];
    for ($round = 0; $round < $runs; ++$round) {
        foreach ($routes as $path) {
            $before = resources($dir);
            $start = hrtime(true) + 500000000;
            $generators = [];
            for ($i = 0; $i < 4; ++$i) {
                $process = new Process([
                    PHP_BINARY, __DIR__.'/traffic.php', (string) $port, $path,
                    'miss', '8', '0', (string) $seconds, (string) $start,
                ]);
                $process->setTimeout($seconds + 10);
                $process->start();
                $generators[] = $process;
            }
            $requests = $errors = 0;
            $latencies = [];
            foreach ($generators as $process) {
                if ($process->wait() !== 0) {
                    throw new RuntimeException($process->getErrorOutput());
                }
                $result = json_decode(explode("\n", $process->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
                $requests += $result['requests'];
                $errors += $result['errors'];
                $latencies[] = $result['latency_us'];
            }
            if ($errors || !$requests) {
                throw new RuntimeException("Invalid sample, $errors errors");
            }
            $after = resources($dir);
            $name = $path ?: $backend;
            $results[$round][$name] = [
                'rps' => round($requests / $seconds),
                'nginx_ticks' => $after['cpu_ticks'] - $before['cpu_ticks'],
                'errors' => $errors,
                'generator_latency_us' => $latencies,
            ];
            fprintf(STDERR, "%d %s %d rps\n", $round + 1, $name, $results[$round][$name]['rps']);
        }
        $routes[] = array_shift($routes);
    }

    return $results;
}
