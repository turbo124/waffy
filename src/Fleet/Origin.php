<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Fleet;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use RuntimeException;
use Turbo124\Waffy\CrowdSec;
use Turbo124\Waffy\Policy\Database;

/** One dedicated LAPI and its Nginx stream, reached over loopback or a local tunnel. */
final readonly class Origin implements Target
{
    private const LEASE = 14400;

    public function __construct(
        private CrowdSec $api,
        #[\SensitiveParameter] private string $readerKey,
        private string $monitor,
        private ClientInterface $client = new Client(),
    ) {
        if (trim($readerKey) === '' || !preg_match('~^http://(?:127\.0\.0\.1|\[::1\]):[0-9]{1,5}$~D', $monitor)) {
            throw new InvalidArgumentException('Expected a reader key and loopback status URL.');
        }
    }

    public function identity(): string
    {
        return $this->api->endpoint();
    }

    /** @param list<string> $batch
     * @return array<array-key,mixed>
     */
    private function read(array $batch = []): array
    {
        $path = $batch ? '/check' : '/status';
        $response = $this->client->request($batch ? 'POST' : 'GET', $this->monitor . $path, [
            'allow_redirects' => false, 'proxy' => '', 'timeout' => 5, 'connect_timeout' => 2,
        ] + ($batch ? ['json' => $batch] : []));
        $status = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if ($response->getStatusCode() !== 200 || !is_array($status)
            || !is_string($status['version'] ?? null) || !is_int($status['active'] ?? null)) {
            throw new RuntimeException('Invalid policy health response.');
        }

        return $status;
    }

    private function matches(int $deadline, float $remaining): bool
    {
        return $remaining > 0 && ($deadline === 0
            ? $remaining >= self::LEASE / 2
            : abs($deadline - Database::now() - $remaining * 1000) <= 3000);
    }

    public function sync(array $desired, string $owner, string $operation): Delivery
    {
        if (count($desired) > 100000) {
            return new Delivery('capacity');
        }
        $actual = $this->api->inventory($this->readerKey);
        $removed = array_diff_key($actual, $desired);
        if (!$desired && $removed) {
            $this->api->clearDenyList();

            return new Delivery('removing');
        }
        if ($removed) {
            // Bound each pass so a large change can be superseded by a newer revision.
            foreach (array_slice(array_keys($removed), 0, 100) as $address) {
                $this->api->removeDeny($address);
            }

            return new Delivery('removing');
        }
        $batches = [];
        foreach ($desired as $ip => $deadline) {
            if (!$this->matches($deadline, $actual[$ip] ?? 0)) {
                $batches[$deadline][] = $ip;
            }
        }
        $writes = 0;
        foreach ($batches as $deadline => $ips) {
            foreach (array_chunk($ips, 1000) as $batch) {
                $seconds = $deadline ? (int) ceil(($deadline - Database::now()) / 1000) : self::LEASE;
                if ($seconds > 0) {
                    // CrowdSec prefers the longest decision. Shorten within this
                    // batch only, immediately before replacing the owned bans.
                    foreach ($batch as $ip) {
                        if ($deadline && ($actual[$ip] ?? 0) > $seconds + 3) {
                            $this->api->removeDeny($ip);
                        }
                    }
                    $seconds = $deadline ? (int) ceil(($deadline - Database::now()) / 1000) : self::LEASE;
                    if ($seconds > 0) {
                        $this->api->addMany($batch, $seconds);
                    }
                }
                if (++$writes === 10) {
                    break 2;
                }
            }
        }
        if ($writes) {
            return new Delivery('publishing');
        }

        $initial = $this->read();
        if (($initial['ready'] ?? null) !== true || $initial['active'] !== count($desired)) {
            return new Delivery('waiting');
        }
        $version = $initial['version'];
        foreach (array_chunk(array_keys($desired), 1000) as $batch) {
            $check = $this->read($batch);
            $ttls = $check['remaining'] ?? null;
            if ($check['version'] !== $version || !is_array($ttls) || count($ttls) !== count($batch)) {
                return new Delivery('waiting');
            }
            foreach ($batch as $i => $ip) {
                $ttl = $ttls[$i] ?? null;
                if ((!is_float($ttl) && !is_int($ttl)) || !$this->matches($desired[$ip], $ttl)) {
                    return new Delivery('waiting');
                }
            }
        }
        $last = $this->read();
        if (!is_string($version) || $version === '' || $last['version'] !== $version || ($last['ready'] ?? null) !== true
            || $last['active'] !== count($desired) || !is_bool($last['shadow'] ?? null) || $last['shadow'] !== ($initial['shadow'] ?? null)) {
            return new Delivery('waiting');
        }

        return new Delivery($last['shadow'] === false ? 'verified' : 'shadow', version: $version);
    }
}
