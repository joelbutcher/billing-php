<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports;

/**
 * Generates fresh, lexicographically sortable identifiers for new aggregates and
 * value objects. Returns the raw ULID string; callers wrap it in a typed id.
 */
interface IdGenerator
{
    public function ulid(): string;
}
