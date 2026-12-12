<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\Money\Money;
use LogicException;

/**
 * Thrown when a {@see JournalEntry} would not balance to zero per currency.
 *
 * An unbalanced entry is a programmer error in a posting policy — never an
 * expected runtime outcome — so this is an exception, not a `Result` error.
 */
final class UnbalancedJournalEntry extends LogicException
{
    public static function empty(): self
    {
        return new self('A journal entry must contain at least one line.');
    }

    public static function forCurrency(string $currency, Money $imbalance): self
    {
        return new self(
            "Journal entry does not balance to zero for currency {$currency}: debits minus credits is {$imbalance}.",
        );
    }
}
