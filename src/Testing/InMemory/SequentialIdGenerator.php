<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use Psl\Math;
use Psl\Str\Byte;

/**
 * A deterministic {@see IdGenerator}: each call returns the next ordinal encoded
 * as a 26-character Crockford base32 string, so ids are ULID-shaped, distinct and
 * lexicographically sortable in generation order — reproducible across runs.
 */
final class SequentialIdGenerator implements IdGenerator
{
    /** Crockford base32 — excludes I, L, O, U; ascending ASCII keeps ids sortable. */
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int WIDTH = 26;

    private int $next;

    public function __construct(int $from = 1)
    {
        $this->next = $from;
    }

    public function ulid(): string
    {
        return $this->encode($this->next++);
    }

    private function encode(int $ordinal): string
    {
        $digits = '';

        do {
            $digits = self::ALPHABET[$ordinal % 32] . $digits;
            $ordinal = Math\div($ordinal, 32);
        } while ($ordinal > 0);

        return Byte\pad_left($digits, self::WIDTH, '0');
    }
}
