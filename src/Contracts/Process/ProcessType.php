<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use InvalidArgumentException;
use Psl\Regex;

/**
 * The stable type name of a process manager — the discriminator a
 * {@see ProcessStateStore} partitions state by, so two processes correlated by
 * the same workflow never read each other's state.
 *
 * Like a serialized event name, this is a wire/storage identifier: renaming the
 * PHP class must never change it. The lower_snake_case rule is enforced here for
 * the same reason {@see \JoelButcher\Billing\Core\Shared\EventNames} enforces the
 * `billing.{aggregate}.{event}` convention — a typo becomes an unreachable process state
 * store, silently, forever.
 */
final readonly class ProcessType
{
    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final newline,
     * so `"order_settlement\n"` would pass and become a permanent identifier that never
     * equals the name it looks like.
     */
    private const string NAME_PATTERN = '/^[a-z]+(_[a-z]+)*\z/';

    /** @var non-empty-string */
    public string $value;

    public function __construct(string $value)
    {
        if (!Regex\matches($value, self::NAME_PATTERN)) {
            throw new InvalidArgumentException("Process type \"{$value}\" must be a lower_snake_case name.");
        }

        /** @var non-empty-string $value the pattern requires at least one letter */
        $this->value = $value;
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /**
     * @return non-empty-string
     */
    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $other->value === $this->value;
    }
}
