<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Fleet;

final class RateLimited extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Cloudflare rate limited the request (HTTP 429).');
    }
}
