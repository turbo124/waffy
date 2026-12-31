<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use RuntimeException;
use Throwable;

/** Synchronous adapter for Waffy. Use NativePolicy for caller-supplied request IDs. */
final readonly class ManagedNative
{
    public function __construct(public NativePolicy $policy, private Native $target)
    {
    }

    public function addDeny(string $ip, ?int $ttlSeconds = null): bool
    {
        return $this->deliver($this->policy->blockMany([$ip], bin2hex(random_bytes(16)), $ttlSeconds));
    }

    public function removeDeny(string $ip): bool
    {
        return $this->deliver($this->policy->unblockMany([$ip], bin2hex(random_bytes(16))));
    }

    public function clearDenyList(): bool
    {
        return $this->deliver($this->policy->clearDenyList(bin2hex(random_bytes(16))));
    }

    /** @param array{requestId:string,revision:int} $receipt */
    private function deliver(array $receipt): bool
    {
        try {
            $this->policy->reconcile($this->target);
        } catch (Throwable $error) {
            throw new RuntimeException(sprintf(
                'Policy revision %d accepted (request %s), delivery unconfirmed. Reconcile the policy.',
                $receipt['revision'], $receipt['requestId']
            ), 0, $error);
        }

        return true;
    }
}
