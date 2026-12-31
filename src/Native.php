<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use Generator;
use UnexpectedValueException;

final readonly class Native extends SocketDenyList
{
    protected const DRIVER = 'native';

    /**
     * @internal
     * @param array<string,string> $head
     * @return array{policy:string,token:string,revision:int}
     */
    private function identity(array $head): array
    {
        return ['policy' => $head['id'], 'token' => $head['token'], 'revision' => (int) $head['revision']];
    }

    /**
     * @internal Stage from a stable database read transaction. Two passes keep
     * memory bounded and include the absolute deadlines in the manifest.
     * @param array<string,string> $head
     * @param callable(): iterable<string> $entries
     */
    public function stagePolicy(array $head, callable $entries): string
    {
        $count = 0;
        $digest = '';
        foreach ($this->chunks($entries()) as $chunk) {
            $count += count($chunk);
            $digest = hash('sha256', $digest . implode("\n", $chunk));
        }
        $id = bin2hex(random_bytes(16));
        $upload = $this->identity($head) + ['id' => $id];
        $this->request('PUT', 'snapshot', $upload + [
            'action' => 'begin', 'count' => $count, 'ttl' => 0, 'digest' => $digest ?: hash('sha256', ''),
        ]);
        $offset = 0;
        foreach ($this->chunks($entries()) as $chunk) {
            $this->request('PUT', 'snapshot', $upload + ['action' => 'append', 'offset' => $offset, 'keys' => $chunk]);
            $offset += count($chunk);
        }

        return $id;
    }

    /**
     * @internal
     * @param array<string,string> $head
     */
    public function commitPolicy(array $head, string $id): void
    {
        $this->request('PUT', 'snapshot', $this->identity($head) + ['id' => $id, 'action' => 'commit']);
    }

    /**
     * @internal
     * @param array<string,string> $head
     */
    public function applyPolicyEdit(array $head, string $networks): void
    {
        $keys = json_decode($networks, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($keys) || !array_is_list($keys) || count($keys) !== (int) $head['batch_size']
            || !in_array($head['operation'], ['block', 'unblock'], true)) {
            throw new UnexpectedValueException('Invalid policy edit.');
        }
        $this->request($head['operation'] === 'block' ? 'PUT' : 'DELETE', 'entries', $this->identity($head) + [
            'parent' => $head['parent'], 'keys' => $keys, 'ttl' => 0, 'expiresAt' => (int) $head['expires_at'],
        ]);
    }

    /**
     * @param iterable<string> $entries
     * @return Generator<int,list<string>>
     */
    private function chunks(iterable $entries): Generator
    {
        $chunk = [];
        foreach ($entries as $entry) {
            $chunk[] = $entry;
            if (count($chunk) === self::PAGE_SIZE) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk) {
            yield $chunk;
        }
    }
}
