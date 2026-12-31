<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use InvalidArgumentException;
use RuntimeException;
use Turbo124\Waffy\Policy\Database;
use Turbo124\Waffy\Policy\Publisher;

/**
 * Transactional desired policy for one native zone. A receipt records durable
 * acceptance. Delivery is a separate, retryable operation.
 *
 * @phpstan-type Receipt array{requestId:string, revision:int, acceptedAt:int, expiresAt:int}
 */
final readonly class NativePolicy
{
    public function __construct(private string $path)
    {
        Database::validatePath($path);
    }

    public static function initialize(string $path, int $capacity = 4096): self
    {
        Database::initialize($path, $capacity);

        return new self($path);
    }

    public function backupTo(string $destination): self
    {
        (new Database($this->path))->backup($destination);

        return new self($destination);
    }

    /**
     * @param list<string> $addresses
     * @return Receipt
     */
    public function blockMany(array $addresses, string $requestId, ?int $ttlSeconds = null,
        string $actor = 'application', string $reason = ''): array
    {
        return $this->record('block', $addresses, $requestId, $ttlSeconds, $actor, $reason);
    }

    /**
     * @param list<string> $addresses
     * @return Receipt
     */
    public function unblockMany(array $addresses, string $requestId,
        string $actor = 'application', string $reason = ''): array
    {
        return $this->record('unblock', $addresses, $requestId, null, $actor, $reason);
    }

    /**
     * @param list<string> $addresses
     * @return Receipt
     */
    public function replaceDenyList(array $addresses, string $requestId, ?int $ttlSeconds = null,
        string $actor = 'application', string $reason = ''): array
    {
        return $this->record('replace', $addresses, $requestId, $ttlSeconds, $actor, $reason);
    }

    /** @return Receipt */
    public function clearDenyList(string $requestId, string $actor = 'application', string $reason = ''): array
    {
        return $this->record('clear', [], $requestId, null, $actor, $reason);
    }

    /** @return array{policy:string, limit:int, revision:int, delivered:int, verifiedAt:int, lastError:string, pending:bool} */
    public function status(): array
    {
        $row = (new Database($this->path))->head();

        return [
            'policy' => $row['id'], 'limit' => (int) $row['capacity'],
            'revision' => (int) $row['revision'], 'delivered' => (int) $row['delivered'],
            'verifiedAt' => (int) $row['verified_at'], 'lastError' => $row['last_error'],
            'pending' => $row['revision'] !== $row['delivered'] || $row['last_error'] !== '',
        ];
    }

    /** @return array<mixed> Fresh status from the native module. */
    public function reconcile(Native $target): array
    {
        return (new Publisher($this->path, $target))->reconcile();
    }

    /**
     * @param list<string> $addresses
     * @return Receipt
     */
    private function record(string $operation, array $addresses, string $requestId, ?int $ttl,
        string $actor, string $reason): array
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$/D', $requestId)
            || trim($actor) === '' || strlen($actor) > 255 || strlen($reason) > 2048) {
            throw new InvalidArgumentException('Invalid request ID, actor or reason.');
        }
        if ($ttl !== null && ($ttl < 1 || $ttl > 31536000)) {
            throw new InvalidArgumentException('TTL must be between 1 second and 365 days.');
        }
        if (!$addresses && $operation !== 'clear') {
            throw new InvalidArgumentException('Supply addresses or use clearDenyList() explicitly.');
        }

        $unique = [];
        foreach ($addresses as $address) {
            $unique[Address::networkKey($address)] = true;
        }
        $keys = array_keys($unique);
        unset($unique);
        sort($keys, SORT_STRING);
        $payload = json_encode($keys, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $fingerprint = hash('sha256', json_encode([$operation, $ttl, $actor, $reason], JSON_THROW_ON_ERROR) . $payload);

        $db = new Database($this->path);
        return $db->transaction(static function () use (
            $db, $operation, $keys, $ttl, $actor, $reason, $requestId, $fingerprint, $payload
        ): array {
            $prior = $db->row('SELECT revision, fingerprint, accepted_at, expires_at FROM changes WHERE request_id=?', [$requestId]);
            if ($prior !== null) {
                if ($prior['fingerprint'] !== $fingerprint) {
                    throw new RuntimeException('Request ID already belongs to a different change.', 409);
                }
                return ['requestId' => $requestId, 'revision' => (int) $prior['revision'],
                    'acceptedAt' => (int) $prior['accepted_at'], 'expiresAt' => (int) $prior['expires_at']];
            }

            $head = $db->head();
            $revision = (int) $head['revision'] + 1;
            $now = Database::now();
            $expires = $ttl === null ? 0 : $now + $ttl * 1000;
            $db->run('INSERT INTO changes (revision, request_id, fingerprint, token, parent, operation,
                batch_size, networks, expires_at, accepted_at, actor, reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$revision, $requestId, $fingerprint, bin2hex(random_bytes(16)), $head['token'],
                    $operation, count($keys), $payload, $expires, $now, $actor, $reason]);
            $count = $db->edit($operation, $keys, $revision, $expires, $now, (int) $head['entry_count']);
            if ($count > (int) $head['capacity']) {
                throw new RuntimeException('Policy capacity exceeded.', 507);
            }
            // Advancing the head without advancing delivered queues this revision.
            $db->run("UPDATE policy SET entry_count=?, revision=?, last_error='' WHERE singleton=1", [$count, $revision]);

            return ['requestId' => $requestId, 'revision' => $revision, 'acceptedAt' => $now, 'expiresAt' => $expires];
        });
    }
}
