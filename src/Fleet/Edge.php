<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Fleet;

use RuntimeException;
use Turbo124\Waffy\Address;
use Turbo124\Waffy\Cloudflare;

/** Single writer per list. Only delete entries bearing this policy's tag. */
final readonly class Edge implements Target
{
    public function __construct(private Cloudflare $api) {}

    public function identity(): string
    {
        return $this->api->identity();
    }

    public function sync(array $desired, string $owner, string $operation): Delivery
    {
        if ($operation !== '') {
            return match ($this->api->operation($operation)) {
                'completed' => new Delivery('checking'),
                'failed' => new Delivery('operation_failed'),
                default => new Delivery('submitted', $operation),
            };
        }

        foreach ($desired as $ip => $_) {
            Address::normalize($ip, true);
        }
        $seen = $ids = $remove = [];
        foreach ($this->api->inventory(true) as $item) {
            $ip = $item['ip'];
            $id = $item['id'];
            if (isset($seen[$ip]) || isset($ids[$id])) {
                throw new RuntimeException('Inconsistent list pagination.');
            }
            $ids[$id] = $seen[$ip] = true;
            if ($item['comment'] === $owner) {
                if (!isset($desired[$ip])) {
                    $remove[] = $id;
                }
            } elseif (isset($desired[$ip])) {
                return new Delivery('ownership_conflict');
            }
        }

        if ($remove) {
            return new Delivery('submitted', $this->api->queueRemoval(array_slice($remove, 0, 1000)));
        }
        $missing = array_keys(array_diff_key($desired, $seen));
        if ($missing) {
            return new Delivery('submitted', $this->api->queueAdd(array_slice($missing, 0, 1000), $owner));
        }

        return new Delivery('verified');
    }
}
