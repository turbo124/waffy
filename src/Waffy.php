<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use InvalidArgumentException;

final readonly class Waffy
{
    public function __construct(private Deny|SocketDenyList|ManagedNative|CrowdSec|null $nginx = null, private ?Cloudflare $cloudflare = null)
    {
        if (!$nginx && !$cloudflare) {
            throw new InvalidArgumentException('Enable at least one Waffy backend.');
        }
    }

    public function addDeny(string $ip): bool
    {
        $this->cloudflare?->addDeny($ip);
        $this->nginx?->addDeny($ip);

        return true;
    }

    public function removeDeny(string $ip): bool
    {
        $this->cloudflare?->removeDeny($ip);
        $this->nginx?->removeDeny($ip);

        return true;
    }

    public function clearDenyList(): bool
    {
        $this->cloudflare?->clearDenyList();
        $this->nginx?->clearDenyList();

        return true;
    }
}
