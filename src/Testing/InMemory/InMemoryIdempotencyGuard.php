<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use Psl\Iter;

/**
 * An {@see IdempotencyGuard} backed by an in-memory set of claimed keys: the
 * first {@see self::claim()} of a key wins, every later claim of that same key
 * loses. Lets tests prove at-least-once delivery collapses to exactly-once.
 */
final class InMemoryIdempotencyGuard implements IdempotencyGuard
{
    /** @var array<non-empty-string, true> */
    private array $claimed = [];

    public function claim(IdempotencyKey $key): bool
    {
        if (Iter\contains_key($this->claimed, $key->value)) {
            return false;
        }

        $this->claimed[$key->value] = true;

        return true;
    }

    public function hasClaimed(IdempotencyKey $key): bool
    {
        return Iter\contains_key($this->claimed, $key->value);
    }
}
