<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Fleet;

final readonly class Delivery
{
    public function __construct(
        public string $state,
        public string $operation = '',
        public string $version = '',
    ) {}
}
