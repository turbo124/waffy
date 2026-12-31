<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Policy;

use Generator;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** @internal One local database owns one native Nginx zone. */
final readonly class Database
{
    private PDO $db;

    public static function validatePath(string $path): void
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0") || is_link($path)) {
            throw new InvalidArgumentException('Use an absolute, local policy file path.');
        }
    }

    private static function createFile(string $path): void
    {
        self::validatePath($path);
        $file = @fopen($path, 'xb');
        if (!$file) {
            throw new RuntimeException('Cannot create the policy file exclusively. Check the directory and existing file.');
        }
        fclose($file);
        if (!chmod($path, 0600)) {
            throw new RuntimeException('Cannot restrict access to the policy file.');
        }
    }

    public function backup(string $destination): void
    {
        self::createFile($destination);
        $this->run('VACUUM INTO ?', [$destination]);
        // VACUUM INTO can produce a rollback-journal database. Restore the
        // required journal mode and check the independent copy before use.
        $copy = new self($destination, true);
        $copy->checkSnapshot((int) $copy->head()['entry_count']);
    }

    public static function initialize(string $path, int $capacity): void
    {
        if ($capacity < 1 || $capacity > 1_000_000) {
            throw new InvalidArgumentException('Policy capacity must be between 1 and 1000000.');
        }
        self::createFile($path);
        $store = new self($path, true);
        $store->transaction(function () use ($store, $capacity): void {
            $store->db->exec(<<<'SQL'
                CREATE TABLE changes (
                    revision INTEGER PRIMARY KEY CHECK (revision > 0),
                    request_id TEXT NOT NULL UNIQUE,
                    fingerprint TEXT NOT NULL,
                    token TEXT NOT NULL UNIQUE,
                    parent TEXT NOT NULL,
                    operation TEXT NOT NULL CHECK (operation IN ('init','block','unblock','replace','clear')),
                    batch_size INTEGER NOT NULL,
                    networks TEXT NOT NULL,
                    expires_at INTEGER NOT NULL CHECK (expires_at >= 0),
                    accepted_at INTEGER NOT NULL,
                    actor TEXT NOT NULL,
                    reason TEXT NOT NULL
                );
                CREATE TABLE policy (
                    singleton INTEGER PRIMARY KEY CHECK (singleton = 1),
                    id TEXT NOT NULL,
                    capacity INTEGER NOT NULL CHECK (capacity BETWEEN 1 AND 1000000),
                    entry_count INTEGER NOT NULL CHECK (entry_count BETWEEN 0 AND capacity),
                    revision INTEGER NOT NULL REFERENCES changes(revision),
                    delivered INTEGER NOT NULL DEFAULT 0 CHECK (delivered BETWEEN 0 AND revision),
                    verified_at INTEGER NOT NULL DEFAULT 0,
                    last_error TEXT NOT NULL DEFAULT ''
                );
                CREATE TABLE entries (
                    network TEXT PRIMARY KEY,
                    expires_at INTEGER NOT NULL CHECK (expires_at >= 0),
                    version INTEGER NOT NULL REFERENCES changes(revision)
                ) WITHOUT ROWID;
                CREATE INDEX expiry ON entries(expires_at) WHERE expires_at > 0;
                PRAGMA user_version = 1;
            SQL);
            $store->run("INSERT INTO changes VALUES (1, '_init', '', ?, '', 'init', 0, '[]', 0, ?, 'system', '')",
                [bin2hex(random_bytes(16)), self::now()]);
            $store->run('INSERT INTO policy(singleton,id,capacity,entry_count,revision) VALUES(1,?,?,0,1)',
                [bin2hex(random_bytes(16)), $capacity]);
        });
    }

    public function __construct(string $path, bool $initialize = false)
    {
        clearstatcache(true, $path);
        self::validatePath($path);
        if (!is_file($path) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('A policy database and PDO SQLite are required. Initialize a new policy explicitly.');
        }
        // Never create an empty database when a volume is missing.
        $this->db = new PDO('sqlite:' . $path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => true,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->db->exec('PRAGMA foreign_keys=ON');
        $this->db->exec('PRAGMA synchronous=FULL');
        if ($this->run($initialize ? 'PRAGMA journal_mode=WAL' : 'PRAGMA journal_mode')->fetchColumn() !== 'wal'
            || (!$initialize && $this->run('PRAGMA user_version')->fetchColumn() !== '1')) {
            throw new RuntimeException('Unknown or uninitialized Waffy policy database.');
        }
    }

    public static function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function transaction(callable $action, bool $write = true): mixed
    {
        $this->db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $value = $action();
            $this->db->exec('COMMIT');
            return $value;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->exec('ROLLBACK');
            }
            throw $error;
        }
    }

    /** @param list<string|int> $values */
    public function run(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);

        return $statement;
    }

    /**
     * @param list<string|int> $values
     * @return array<string,string>|null
     */
    public function row(string $sql, array $values = []): ?array
    {
        /** @var array<string,string>|false $row */
        $row = $this->run($sql, $values)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string,string> */
    public function head(): array
    {
        return $this->row('SELECT p.*, c.token, c.parent, c.operation, c.batch_size, c.expires_at
            FROM policy p JOIN changes c ON c.revision=p.revision WHERE singleton=1')
            ?? throw new RuntimeException('Missing policy revision. Refusing to publish.');
    }

    /** @param list<string> $keys */
    public function edit(string $operation, array $keys, int $revision, int $deadline, int $now, int $count): int
    {
        if ($operation === 'replace' || $operation === 'clear') {
            $this->db->exec('DELETE FROM entries');
            $count = 0;
        } else {
            // Re-evaluate the current deadline inside the writer transaction.
            // A renewal cannot be deleted by an overdue cleanup.
            $count -= $this->run('DELETE FROM entries WHERE expires_at > 0 AND expires_at <= ?', [$now])->rowCount();
        }
        $delete = $this->db->prepare('DELETE FROM entries WHERE network = ?');
        $insert = $this->db->prepare('INSERT INTO entries VALUES (?,?,?)');
        foreach ($keys as $key) {
            if ($operation !== 'replace') {
                $delete->execute([$key]);
                $count -= $delete->rowCount();
            }
            if ($operation !== 'unblock') {
                $insert->execute([$key, $deadline, $revision]);
                ++$count;
            }
        }

        return $count;
    }

    public function checkSnapshot(int $expected): void
    {
        if ($this->run('PRAGMA quick_check')->fetchColumn() !== 'ok'
            || $this->run('SELECT count(*) FROM entries')->fetchColumn() !== (string) $expected) {
            throw new RuntimeException('Incomplete or damaged policy database. Refusing to publish.');
        }
    }

    /** @return Generator<int,string> Canonical wire key and absolute UTC deadline. */
    public function snapshot(int $at): Generator
    {
        $statement = $this->run("SELECT network || '@' || expires_at FROM entries
            WHERE expires_at=0 OR expires_at > ? ORDER BY network", [$at]);
        while (($entry = $statement->fetchColumn()) !== false) {
            if (!is_string($entry)) {
                throw new RuntimeException('Invalid stored network.');
            }
            yield $entry;
        }
    }
}
