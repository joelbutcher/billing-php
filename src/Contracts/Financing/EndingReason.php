<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use InvalidArgumentException;
use Psl\Regex;

/**
 * Why a lender agreement ended before its term. The core never acts on it: it is carried on
 * the early ending and its notification so you can tell a cancellation from a default
 * without keeping a record of your own.
 *
 * The value is stored with every early ending, so the built-in values never change. A reason
 * of your own is any lower_snake_case name, refused otherwise so a typo cannot become a
 * stored value that never matches the one it looks like.
 */
final readonly class EndingReason
{
    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final newline, so
     * `"cancelled\n"` would pass and be stored as a reason that never equals `cancelled`.
     */
    private const string PATTERN = '/^[a-z][a-z0-9_]*\z/';

    /** @var non-empty-string */
    public string $value;

    public function __construct(string $value)
    {
        if (!Regex\matches($value, self::PATTERN)) {
            throw new InvalidArgumentException("Ending reason \"{$value}\" must be a lower_snake_case name.");
        }

        /** @var non-empty-string $value the pattern requires at least one letter */
        $this->value = $value;
    }

    /** The customer cancelled the agreement, for example within its cooling-off period. */
    public static function cancelled(): self
    {
        return new self('cancelled');
    }

    /** The customer paid the agreement off before its term. */
    public static function settledEarly(): self
    {
        return new self('settled_early');
    }

    /** The customer defaulted and the lender ended the agreement. */
    public static function defaulted(): self
    {
        return new self('defaulted');
    }

    /** A reason of your own, as a lower_snake_case name. */
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $other->value === $this->value;
    }
}
