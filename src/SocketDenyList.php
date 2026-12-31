<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/** Common management protocol for the local njs and native drivers. */
abstract readonly class SocketDenyList
{
    protected const DRIVER = 'nginx';
    protected const PAGE_SIZE = 512;
    private const MAX_BATCH = 4096;
    private const MAX_ENTRIES = 1_000_000;

    /** @var non-empty-string */
    private string $socket;

    public function __construct(string $socket)
    {
        if ($socket === '' || !str_starts_with($socket, '/') || str_contains($socket, "\0")) {
            throw new InvalidArgumentException('Expected an absolute ' . static::DRIVER . ' socket path.');
        }
        if (!defined('CURLOPT_UNIX_SOCKET_PATH') || !defined('CURL_VERSION_UNIX_SOCKETS')
            || !((curl_version()['features'] ?? 0) & CURL_VERSION_UNIX_SOCKETS)) {
            throw new RuntimeException('The ' . static::DRIVER . ' driver requires PHP cURL with Unix socket support.');
        }
        $this->socket = $socket;
    }

    public function addDeny(string $ip, ?int $ttlSeconds = null): bool
    {
        return $this->addMany([$ip], $ttlSeconds);
    }

    public function removeDeny(string $ip): bool
    {
        return $this->removeMany([$ip]);
    }

    /** @param list<string> $addresses */
    public function addMany(array $addresses, ?int $ttlSeconds = null): bool
    {
        return $this->write('PUT', 'entries', $addresses, $ttlSeconds);
    }

    /** @param list<string> $addresses */
    public function removeMany(array $addresses): bool
    {
        return $this->write('DELETE', 'entries', $addresses);
    }

    /** @param list<string> $addresses */
    public function replaceDenyList(array $addresses, ?int $ttlSeconds = null): bool
    {
        if ($addresses === []) {
            throw new InvalidArgumentException('Use clearDenyList() to publish an empty list.');
        }

        return $this->write('PUT', 'snapshot', $addresses, $ttlSeconds);
    }

    public function clearDenyList(): bool
    {
        return $this->write('PUT', 'snapshot', []);
    }

    /** @return list<string> Normalized addresses, excluding expired entries. */
    public function getDenyList(): array
    {
        $path = 'entries';
        $offset = 0;
        $addresses = [];
        do {
            $data = $this->request('GET', $path);
            $keys = $data['keys'] ?? null;
            if (!is_array($keys) || !array_is_list($keys)) {
                throw new UnexpectedValueException('Missing ' . static::DRIVER . ' entry list.');
            }

            foreach ($keys as $key) {
                if (!is_string($key) || !preg_match('~^([a-f0-9]{8}|[a-f0-9]{32})/([0-9]{1,3})$~D', $key, $parts)) {
                    throw new UnexpectedValueException('Invalid ' . static::DRIVER . ' entry.');
                }
                $addresses[] = Address::normalize(inet_ntop((string) hex2bin($parts[1])) . '/' . $parts[2]);
            }

            $next = $data['next'] ?? null;
            if ($next === null) {
                break;
            }
            if (!is_int($next) || $next <= $offset || $next > self::MAX_ENTRIES
                || !is_string($data['cursor'] ?? null)) {
                throw new UnexpectedValueException('Invalid ' . static::DRIVER . ' export cursor.');
            }
            $offset = $next;
            $path = 'entries?' . http_build_query(['offset' => $offset, 'cursor' => $data['cursor']]);
        } while (true);

        sort($addresses, SORT_STRING);

        return $addresses;
    }

    /** @return array<mixed> */
    public function status(): array
    {
        return $this->request('GET', 'status');
    }

    /**
     * @param 'PUT'|'DELETE' $method
     * @param list<string> $addresses
     */
    private function write(string $method, string $path, array $addresses, ?int $ttlSeconds = null): bool
    {
        if ($ttlSeconds !== null && ($ttlSeconds < 1 || $ttlSeconds > 31536000)) {
            throw new InvalidArgumentException('TTL must be between 1 second and 365 days.');
        }
        if ($addresses === [] && $path === 'entries') {
            return true;
        }

        $keys = [];
        foreach ($addresses as $address) {
            $keys[Address::networkKey($address)] = true;
        }

        if ($path === 'snapshot') {
            return $this->publish(array_keys($keys), $ttlSeconds ?? 0);
        }
        if (count($keys) > self::MAX_BATCH) {
            throw new InvalidArgumentException('An incremental update can contain at most 4096 unique entries.');
        }
        $data = $this->request($method, $path, ['keys' => array_keys($keys), 'ttl' => $ttlSeconds ?? 0]);
        if (($data['ok'] ?? null) !== true) {
            throw new UnexpectedValueException('Missing ' . static::DRIVER . ' write acknowledgement.');
        }

        return true;
    }

    /** @param list<string> $keys */
    private function publish(array $keys, int $ttl): bool
    {
        $id = bin2hex(random_bytes(16));
        $count = count($keys);
        // The server checks the digest chain at commit, including chunk order.
        $digest = '';
        for ($offset = 0; $offset < $count; $offset += self::PAGE_SIZE) {
            $digest = hash('sha256', $digest . implode("\n", array_slice($keys, $offset, self::PAGE_SIZE)));
        }
        $result = $this->request('PUT', 'snapshot', [
            'action' => 'begin', 'id' => $id, 'count' => $count, 'ttl' => $ttl,
            'digest' => $digest ?: hash('sha256', ''),
        ]);
        $previous = self::MAX_ENTRIES + 1;
        while (($result['remaining'] ?? null) !== 0) {
            $remaining = $result['remaining'] ?? null;
            if (!is_int($remaining) || $remaining < 0 || $remaining >= $previous) {
                throw new UnexpectedValueException('Invalid ' . static::DRIVER . ' staging progress.');
            }
            $previous = $remaining;
            $result = $this->request('PUT', 'snapshot', ['action' => 'prepare', 'id' => $id]);
        }

        for ($offset = 0; $offset < $count; $offset += self::PAGE_SIZE) {
            $this->request('PUT', 'snapshot', [
                'action' => 'append', 'id' => $id, 'offset' => $offset,
                'keys' => array_slice($keys, $offset, self::PAGE_SIZE),
            ]);
        }

        $data = $this->request('PUT', 'snapshot', ['action' => 'commit', 'id' => $id]);
        if (($data['ok'] ?? null) !== true || ($data['count'] ?? null) !== $count) {
            throw new UnexpectedValueException('Missing ' . static::DRIVER . ' publication acknowledgement.');
        }

        return true;
    }

    /**
     * @param 'GET'|'PUT'|'DELETE' $method
     * @param array<string, mixed>|null $body
     * @return array<mixed>
     */
    protected function request(string $method, string $path, ?array $body = null): array
    {
        // Force a Unix socket transport even if the host application sets HTTP_PROXY.
        $handle = curl_init("http://localhost/v1/$path");
        if (!$handle || !curl_setopt_array($handle, [
            CURLOPT_UNIX_SOCKET_PATH => $this->socket,
            CURLOPT_PROXY => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ])) {
            throw new RuntimeException('Cannot configure the ' . static::DRIVER . ' socket.');
        }
        if ($body !== null && !curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Cannot set the ' . static::DRIVER . ' request body.');
        }
        // A sweep removes up to 128 expired keys. Never loop indefinitely
        // if another writer keeps replenishing them.
        $sweeps = 0;
        do {
            if (++$sweeps > intdiv(self::MAX_ENTRIES, 128) + 1) {
                throw new RuntimeException(static::DRIVER . ' expiry cleanup exceeded the list capacity.');
            }
            $response = curl_exec($handle);
            if (!is_string($response)) {
                throw new RuntimeException(static::DRIVER . ' socket request failed: ' . curl_error($handle));
            }

            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $data = json_decode($response, true);
            if ($status !== 200 || !is_array($data)) {
                $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'Invalid response';
                throw new RuntimeException(static::DRIVER . " $method $path (HTTP $status): $error", $status);
            }
        } while (($data['sweeping'] ?? false) === true);

        return $data;
    }
}
