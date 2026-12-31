<?php

declare(strict_types=1);

namespace Turbo124\Waffy\Fleet;

interface Target
{
    public function identity(): string;

    /** @param array<string,int> $desired Normalized networks with absolute millisecond deadlines, zero for permanent. */
    public function sync(array $desired, string $owner, string $operation): Delivery;
}
