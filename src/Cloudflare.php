<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use RuntimeException;

final readonly class Cloudflare
{
    private string $base;

    public function __construct(
        string $accountId,
        private string $listId,
        #[\SensitiveParameter] private string $token,
        private ClientInterface $client = new Client(),
    ) {
        if (!preg_match('/^[a-f0-9]{32}$/iD', $accountId)
            || !preg_match('/^[a-f0-9]{32}$/iD', $listId) || trim($token) === '') {
            throw new InvalidArgumentException('Cloudflare requires account and list IDs and an API token.');
        }
        $this->base = "https://api.cloudflare.com/client/v4/accounts/$accountId/rules/lists/";
    }

    public function addDeny(string $ip): bool
    {
        return $this->mutate('POST', [['ip' => Address::normalize($ip, true)]]);
    }

    public function removeDeny(string $ip): bool
    {
        $address = Address::normalize($ip, true);
        foreach ($this->items() as $id => $value) {
            if ($address === $value) {
                return $this->mutate('DELETE', ['items' => [['id' => $id]]]);
            }
        }

        return true;
    }

    public function clearDenyList(): bool
    {
        return $this->mutate('PUT', []);
    }

    /** @return list<string> */
    public function getDenyList(): array
    {
        return iterator_to_array($this->items(), false);
    }

    /** @return \Generator<string, string> */
    private function items(): \Generator
    {
        foreach ($this->inventory() as $row) {
            yield $row['id'] => $row['ip'];
        }
    }

    public function isUnusedIpList(string $expectedName): bool
    {
        $list = $this->request('GET', $this->listId)['result'];

        return ($list['id'] ?? null) === $this->listId && ($list['kind'] ?? null) === 'ip'
            && ($list['name'] ?? null) === $expectedName && ($list['num_items'] ?? null) === 0
            && ($list['num_referencing_filters'] ?? null) === 0 && !$this->inventory(true)->valid();
    }

    public function identity(): string
    {
        return $this->base . $this->listId;
    }

    /** @return \Generator<int,array{id:string,ip:string,comment:string}> */
    public function inventory(bool $bulk = false): \Generator
    {
        $cursor = null;
        $seen = [];
        do {
            $query = $cursor === null ? [] : ['cursor' => $cursor];
            if ($bulk) {
                $query['per_page'] = '1000';
            }
            $data = $this->request('GET', "$this->listId/items", ['query' => $query]);
            if (!array_is_list($data['result'])) {
                throw new RuntimeException('Invalid Cloudflare list response.');
            }
            foreach ($data['result'] as $item) {
                if (!is_array($item) || !is_string($item['ip'] ?? null)
                    || !is_string($item['id'] ?? null) || $item['id'] === '' || !is_string($item['comment'] ?? '')) {
                    throw new RuntimeException('Expected a Cloudflare IP list.');
                }
                yield ['id' => $item['id'], 'ip' => Address::normalize($item['ip'], true), 'comment' => $item['comment'] ?? ''];
            }
            $cursors = $data['result_info']['cursors'] ?? [];
            if (!is_array($cursors)) {
                throw new RuntimeException('Invalid Cloudflare pagination.');
            }
            $cursor = $cursors['after'] ?? null;
            if ($cursor === null || $cursor === '') {
                return;
            }
            if (!is_string($cursor) || isset($seen[$cursor])) {
                throw new RuntimeException('Invalid Cloudflare pagination cursor.');
            }
            $seen[$cursor] = true;
        } while (true);
    }

    /** @param non-empty-list<string> $addresses */
    public function queueAdd(array $addresses, string $owner): string
    {
        return $this->submit('POST', array_map(static fn (string $ip) => [
            'ip' => Address::normalize($ip, true), 'comment' => $owner,
        ], $addresses));
    }

    /** @param non-empty-list<string> $ids */
    public function queueRemoval(array $ids): string
    {
        return $this->submit('DELETE', ['items' => array_map(static fn (string $id) => ['id' => $id], $ids)]);
    }

    public function operation(string $id): string
    {
        if (!preg_match('/^[a-z0-9_-]+$/iD', $id)) {
            throw new InvalidArgumentException('Invalid Cloudflare operation ID.');
        }
        $status = $this->request('GET', "bulk_operations/$id")['result']['status'] ?? null;
        if (!is_string($status) || !in_array($status, ['pending', 'running', 'completed', 'failed'], true)) {
            throw new RuntimeException('Unknown Cloudflare operation state.');
        }

        return $status;
    }

    /** @param array<mixed> $body */
    private function submit(string $method, array $body): string
    {
        $data = $this->request($method, "$this->listId/items", ['json' => $body]);
        $id = $data['result']['operation_id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-z0-9_-]+$/iD', $id)) {
            throw new RuntimeException('Missing Cloudflare operation ID.');
        }

        return $id;
    }

    /** @param array<mixed> $body */
    private function mutate(string $method, array $body): bool
    {
        $id = $this->submit($method, $body);
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            if ($attempt > 0) {
                usleep(min(2000000, 250000 * $attempt));
            }
            $status = $this->operation($id);
            if ($status === 'completed') {
                return true;
            }
            if (!in_array($status, ['pending', 'running'], true)) {
                throw new RuntimeException("Cloudflare list operation $id failed.");
            }
        }

        throw new RuntimeException("Cloudflare operation $id still pending. Check its status before retrying.");
    }

    /**
     * @param array{query?: array<string, string>, json?: array<mixed>} $options
     * @return array{result: array<mixed>, result_info?: array<mixed>}
     */
    private function request(string $method, string $path, array $options = []): array
    {
        $response = $this->client->request($method, $this->base . $path, $options + [
            'headers' => ['Authorization' => "Bearer $this->token"],
            'allow_redirects' => false,
            'http_errors' => false,
            'connect_timeout' => 5,
            'timeout' => 15,
        ]);
        $code = $response->getStatusCode();
        if ($code === 429) {
            $delay = $response->getHeaderLine('Retry-After');
            throw new Fleet\RateLimited(ctype_digit($delay) ? (int) $delay : max(1, (strtotime($delay) ?: time() + 60) - time()));
        }
        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data) || $code < 200 || $code >= 300 || ($data['success'] ?? null) !== true
            || !is_array($data['result'] ?? null) || !is_array($data['result_info'] ?? [])) {
            throw new RuntimeException("Cloudflare $method $path failed (HTTP $code).");
        }

        return ['result' => $data['result'], 'result_info' => $data['result_info'] ?? []];
    }
}
