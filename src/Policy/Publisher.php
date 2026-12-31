<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Policy;

use RuntimeException;
use Throwable;
use Turbo124\Waffy\Native;

/** @internal A single publisher per local database, with no expiring lease. */
final readonly class Publisher
{
    public function __construct(private string $path, private Native $target)
    {
    }

    /** @return array<mixed> */
    public function reconcile(): array
    {
        $lock = @fopen($this->path . '.publisher.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the policy publisher lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock the policy publisher.');
            }
            $db = new Database($this->path);
            try {
                return $this->deliver($db);
            } catch (Throwable $error) {
                // Retain the last confirmed revision. A lost response can
                // mean the runtime has already applied the pending change.
                $message = substr($error->getMessage(), 0, 512);
                $db->run('UPDATE policy SET last_error=? WHERE last_error<>?', [$message, $message]);
                throw $error;
            }
        } finally {
            fclose($lock);
        }
    }

    /** @return array<mixed> */
    private function deliver(Database $db): array
    {
        $live = $this->target->status();
        $head = $db->head();
        $this->validateTarget($head, $live);
        $revision = (int) $head['revision'];
        $alreadyApplied = $live['ready'] && $live['revision'] === $revision;
        if ($alreadyApplied && (int) $head['delivered'] === $revision && $head['last_error'] === '') {
            return $live;
        }

        $edit = null;
        $upload = null;
        if (!$alreadyApplied) {
            if ($live['ready']) {
                $ancestor = $db->row('SELECT token FROM changes WHERE revision=?', [$live['revision']]);
                if (($ancestor['token'] ?? null) !== $live['token']) {
                    throw new RuntimeException('Native policy history diverges from this database.', 409);
                }
            } elseif ($head['delivered'] === $head['revision']) {
                $db->run("UPDATE policy SET last_error='Waiting for native recovery' WHERE revision=?", [$revision]);
            }
            if ($live['ready'] && $live['revision'] === $revision - 1
                && $live['token'] === $head['parent'] && in_array($head['operation'], ['block', 'unblock'], true)
                && (int) $head['batch_size'] <= 4096) {
                // Cap deltas at the wire batch limit. Larger edits and
                // missed revisions use a single atomic full publication.
                $row = $db->row('SELECT networks FROM changes WHERE revision=?', [$revision]);
                $edit = $row['networks'] ?? null;
            }
            if ($edit === null) {
                $upload = $db->transaction(function () use ($db, $head): ?string {
                    return $db->head()['token'] === $head['token'] ? $this->stage($db, $head) : null;
                }, write: false);
            }
        }

        // Usually only activation and acknowledgement serialize with writers.
        // If the head changed, rebuild once under the write lock. Continuous
        // edits must not starve a cold instance or activate the stale upload.
        return $db->transaction(function () use ($db, $head, $edit, $upload): array {
            $current = $db->head();
            if ($current['token'] !== $head['token']) {
                $this->validateTarget($current, $this->target->status());
                $head = $current;
                $upload = $this->stage($db, $head);
            }
            $revision = (int) $head['revision'];
            if ($upload !== null) {
                $this->target->commitPolicy($head, $upload);
            } elseif ($edit !== null) {
                $this->target->applyPolicyEdit($head, $edit);
            }
            $active = $this->target->status();
            $this->validateTarget($head, $active);
            if (!$active['ready'] || $active['revision'] !== $revision || $active['token'] !== $head['token']) {
                throw new RuntimeException('Native policy activation was not confirmed.');
            }
            $db->run("UPDATE policy SET delivered=?, verified_at=?, last_error='' WHERE singleton=1",
                [$revision, Database::now()]);

            return $active;
        });
    }

    /** @param array<string,string> $head */
    private function stage(Database $db, array $head): string
    {
        $db->checkSnapshot((int) $head['entry_count']);
        $at = Database::now();

        return $this->target->stagePolicy($head, static fn () => $db->snapshot($at));
    }

    /**
     * @param array<string,string> $head
     * @param array<mixed> $live
     * @phpstan-assert array{revision:int,ready:bool,token:string,...} $live
     */
    private function validateTarget(array $head, array $live): void
    {
        if (($live['driver'] ?? null) !== 'native' || ($live['policy'] ?? null) !== $head['id']
            || ($live['limit'] ?? null) !== (int) $head['capacity'] || !is_int($live['revision'] ?? null)
            || !is_bool($live['ready'] ?? null) || !is_string($live['token'] ?? null)) {
            throw new RuntimeException('Unexpected native policy, capacity or module version.', 409);
        }
        if ($live['revision'] > (int) $head['revision']
            || ($live['ready'] && $live['revision'] === (int) $head['revision'] && $live['token'] !== $head['token'])) {
            throw new RuntimeException('Native revision is newer than or conflicts with the database.', 409);
        }
    }
}
