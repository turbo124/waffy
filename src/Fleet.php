<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Turbo124\Waffy\Fleet\Delivery;
use Turbo124\Waffy\Fleet\RateLimited;
use Turbo124\Waffy\Fleet\Target;
use Turbo124\Waffy\Policy\Database;

/** Each target has an independent watch process and a durable delivery cursor. */
final readonly class Fleet
{
    private Database $db;
    public NativePolicy $policy;

    public function __construct(private string $path)
    {
        $this->policy = new NativePolicy($path);
        $this->db = new Database($path);
        if ((int) $this->db->head()['capacity'] > 100000) {
            throw new InvalidArgumentException('Fleet capacity cannot exceed 100000.');
        }
        $this->db->run("CREATE TABLE IF NOT EXISTS destinations (
            name TEXT PRIMARY KEY, identity TEXT UNIQUE NOT NULL,
            state TEXT NOT NULL DEFAULT 'new', operation TEXT NOT NULL DEFAULT '',
            version TEXT NOT NULL DEFAULT '', delivered INTEGER NOT NULL DEFAULT 0,
            verified_at INTEGER NOT NULL DEFAULT 0, expires_at INTEGER NOT NULL DEFAULT 0,
            attempts INTEGER NOT NULL DEFAULT 0, retry_at INTEGER NOT NULL DEFAULT 0
        )");
    }

    /** @return array<string,int|string|bool> */
    public function status(string $name): array
    {
        $row = $this->db->row('SELECT d.*, p.revision FROM destinations d CROSS JOIN policy p WHERE d.name=?', [$name])
            ?? throw new RuntimeException('Unknown fleet destination.');
        $now = Database::now();
        $age = $now - (int) $row['verified_at'];
        $expired = (int) $row['expires_at'] > 0 && (int) $row['expires_at'] <= $now;

        return [
            'name' => $name, 'state' => $row['state'], 'desired' => (int) $row['revision'],
            'delivered' => (int) $row['delivered'], 'verified_ms' => (int) $row['verified_at'],
            'retry_ms' => (int) $row['retry_at'], 'version' => $row['version'],
            'expires_ms' => (int) $row['expires_at'], 'operation' => $row['operation'],
            'current' => $row['state'] === 'verified' && $row['revision'] === $row['delivered']
                && !$expired && $age >= 0 && $age < 120000,
        ];
    }

    /** @return array{string,int,int,array<string,int>} */
    private function snapshot(): array
    {
        return $this->db->transaction(function (): array {
            $head = $this->db->head();
            $this->db->checkSnapshot((int) $head['entry_count']);
            $desired = [];
            $expiry = 0;
            foreach ($this->db->snapshot(Database::now()) as $entry) {
                [$network, $deadline] = explode('@', $entry);
                [$hex, $bits] = explode('/', $network);
                $ip = inet_ntop((string) hex2bin($hex)) . "/$bits";
                if (Address::networkKey($ip) !== $network) {
                    throw new RuntimeException('Invalid policy network.');
                }
                $desired[Address::normalize($ip)] = (int) $deadline;
                if ($deadline !== '0' && (!$expiry || (int) $deadline < $expiry)) {
                    $expiry = (int) $deadline;
                }
            }

            return ['waffy:' . $head['id'], (int) $head['revision'], $expiry, $desired];
        }, false);
    }

    /** @return array<string,int|string|bool> */
    public function reconcile(string $name, Target $target): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $name)) {
            throw new InvalidArgumentException('Invalid destination name.');
        }
        $lock = fopen("$this->path.$name.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Destination already running or lock unavailable.');
        }

        try {
            $id = hash('sha256', $target->identity());
            $this->db->run('INSERT INTO destinations(name, identity) VALUES(?,?) ON CONFLICT(name) DO NOTHING', [$name, $id]);
            $row = $this->db->row('SELECT * FROM destinations WHERE name=? AND identity=?', [$name, $id])
                ?? throw new RuntimeException('Destination identity changed.');
            if ((int) $row['retry_at'] > Database::now()) {
                return $this->status($name);
            }

            [$owner, $revision, $expiry, $desired] = $this->snapshot();
            // Make an interrupted pass visible, retaining any in-flight operation.
            $this->db->run("UPDATE destinations SET state='checking' WHERE name=?", [$name]);
            $delay = 0;
            try {
                $result = $target->sync($desired, $owner, $row['operation']);
            } catch (Throwable $error) {
                $delay = $error instanceof RateLimited ? max(1, min(86400, $error->retryAfter)) : 0;
                // Never store exception text, headers or URLs containing credentials.
                $result = new Delivery($delay ? 'rate_limited' : 'error', $row['operation']);
            }

            $now = Database::now();
            if ($result->state === 'verified') {
                $this->db->run("UPDATE destinations SET delivered=?, verified_at=?, version=?, expires_at=?,
                    state='verified', operation='', attempts=0, retry_at=0 WHERE name=?",
                    [$revision, $now, $result->version, $expiry, $name]);
            } else {
                $attempts = 0;
                if (in_array($result->state, ['rate_limited', 'error', 'ownership_conflict', 'operation_failed', 'capacity'], true)) {
                    $attempts = min((int) $row['attempts'] + 1, 7);
                    $delay = max($delay, 2 ** ($attempts - 1));
                }
                $this->db->run('UPDATE destinations SET state=?, operation=?, version=?, attempts=?, retry_at=? WHERE name=?',
                    [$result->state, $result->operation, $result->version, $attempts, $delay ? $now + $delay * 1000 : 0, $name]);
            }

            return $this->status($name);
        } finally {
            fclose($lock);
        }
    }
}
