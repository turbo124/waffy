<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use RuntimeException;

/** Experimental writer for a dedicated CrowdSec Local API. Decisions expire. */
final class CrowdSec
{
    private const FILTER = ['origin' => 'waffy', 'scenario' => 'waffy/ip-ban', 'type' => 'ban'];
    private ?string $token = null;

    public function __construct(
        private readonly string $url,
        private readonly string $machine,
        #[\SensitiveParameter] private readonly string $password,
        private readonly int $seconds = 14400,
        private readonly ClientInterface $client = new Client(),
    ) {
        if (!preg_match('~^http://(?:127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$~D', $url)
            || trim($machine) === '' || trim($password) === '' || $seconds < 1) {
            throw new InvalidArgumentException('Expected a loopback CrowdSec URL, machine credentials and a positive lifetime.');
        }
    }

    public function addDeny(string $ip): bool
    {
        return $this->addMany([$ip]);
    }

    /** @param list<string> $addresses */
    public function addMany(array $addresses, ?int $seconds = null): bool
    {
        $seconds ??= $this->seconds;
        if ($seconds < 1) {
            throw new InvalidArgumentException('Expected a positive decision lifetime.');
        }
        if (!$addresses || count($addresses) > 1000) {
            throw new InvalidArgumentException('Provide between 1 and 1000 addresses per alert.');
        }
        $decisions = [];
        foreach ($addresses as $address) {
            $value = Address::normalize($address);
            $decisions[$value] = self::FILTER + [
                'scope' => str_contains($value, '/') ? 'Range' : 'Ip',
                'value' => $value,
                'duration' => $seconds . 's',
            ];
        }

        $check = $this->request('POST', 'allowlists/check', ['json' => ['targets' => array_keys($decisions)]]);
        if (!array_key_exists('results', $check) || ($check['results'] !== [] && $check['results'] !== null)) {
            throw new RuntimeException('CrowdSec could not confirm the batch is free of allowlisted addresses.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $result = $this->request('POST', 'alerts', ['json' => [[
            'scenario' => self::FILTER['scenario'], 'scenario_hash' => '', 'scenario_version' => '',
            'message' => 'Waffy IP decisions', 'events' => [], 'events_count' => count($decisions),
            'source' => ['scope' => '', 'value' => ''], 'capacity' => 0, 'leakspeed' => '',
            'simulated' => false, 'start_at' => $now, 'stop_at' => $now, 'created_at' => $now,
            'decisions' => array_values($decisions),
        ]]]);
        if (!is_string($result[0] ?? null) || $result[0] === '') {
            throw new RuntimeException('CrowdSec did not acknowledge the alert.');
        }

        return true;
    }

    public function endpoint(): string
    {
        return $this->url;
    }

    /** @return array<string,int> Remaining seconds by owned network, using a separate read-only bouncer. */
    public function inventory(#[\SensitiveParameter] string $readerKey): array
    {
        $rows = $this->request('GET', 'decisions', [
            'headers' => ['X-Api-Key' => $readerKey], 'query' => self::FILTER,
        ], false);
        if (!array_is_list($rows)) {
            throw new RuntimeException('Invalid CrowdSec inventory.');
        }
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['origin'] ?? null) !== self::FILTER['origin']
                || ($row['scenario'] ?? null) !== self::FILTER['scenario'] || ($row['type'] ?? null) !== self::FILTER['type']
                || !is_string($row['value'] ?? null) || !is_string($row['duration'] ?? null)
                || !preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(\d+)s$/D', $row['duration'], $parts)) {
                throw new RuntimeException('Unexpected CrowdSec decision.');
            }
            $address = Address::normalize($row['value']);
            $entries[$address] = max($entries[$address] ?? 0, (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (int) $parts[3]);
        }

        return $entries;
    }

    public function removeDeny(string $ip): bool
    {
        return $this->expire(['value' => Address::normalize($ip)]);
    }

    public function clearDenyList(): bool
    {
        return $this->expire([]);
    }

    /** @param array<string, string> $extra */
    private function expire(array $extra): bool
    {
        $result = $this->request('DELETE', 'decisions', ['query' => self::FILTER + $extra]);
        if (!is_string($result['nbDeleted'] ?? null) || !ctype_digit($result['nbDeleted'])) {
            throw new RuntimeException('CrowdSec did not acknowledge the deletion.');
        }

        return true;
    }

    /**
     * @param array{query?: array<string, string>, json?: array<mixed>, headers?: array<string, string>} $options
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $path, #[\SensitiveParameter] array $options, bool $retry = true): array
    {
        if ($path !== 'watchers/login' && !isset($options['headers']['X-Api-Key'])) {
            if ($this->token === null) {
                $login = $this->request('POST', 'watchers/login', ['json' => [
                    'machine_id' => $this->machine, 'password' => $this->password, 'scenarios' => [],
                ]]);
                if (!is_string($login['token'] ?? null) || $login['token'] === '') {
                    throw new RuntimeException('Missing CrowdSec machine token.');
                }
                $this->token = $login['token'];
            }
            $options['headers'] = ['Authorization' => 'Bearer ' . $this->token];
        }
        try {
            $response = $this->client->request($method, "$this->url/v1/$path", $options + [
                'http_errors' => false, 'allow_redirects' => false, 'proxy' => '',
                'connect_timeout' => 2, 'timeout' => 30,
            ]);
        } catch (GuzzleException) {
            throw new RuntimeException('CrowdSec Local API unavailable.');
        }
        $status = $response->getStatusCode();
        if ($status === 401 && $retry && $path !== 'watchers/login') {
            $this->token = null;

            return $this->request($method, $path, $options, false);
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("CrowdSec $path returned HTTP $status.");
        }
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        // LAPI serializes an empty slice of decisions as JSON null.
        if ($data === null && $method === 'GET' && $path === 'decisions') {
            return [];
        }
        if (!is_array($data)) {
            throw new RuntimeException('Invalid CrowdSec response.');
        }

        return $data;
    }
}
