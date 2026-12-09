<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use InvalidArgumentException;

/**
 * A domain identifier backed by an opaque, non-empty string (typically a ULID).
 *
 * Bounded contexts declare their own identity types by extending this base, e.g.
 * `final readonly class RefundId extends Identifier {}`. Aggregate-root ids
 * extend {@see AggregateRootIdentifier} instead. Comparison is type-safe and
 * symmetric: two identifiers are equal only when they share an exact runtime
 * class and value.
 */
abstract readonly class Identifier
{
    /** @var non-empty-string */
    public string $value;

    final public function __construct(string $value)
    {
        if ($value === '') {
            throw new InvalidArgumentException('An identifier value cannot be empty.');
        }

        $this->value = $value;
    }

    final public static function fromString(string $value): static
    {
        return new static($value);
    }

    /**
     * @return non-empty-string
     */
    final public function toString(): string
    {
        return $this->value;
    }

    final public function equals(self $other): bool
    {
        return $other::class === $this::class && $other->value === $this->value;
    }
}
