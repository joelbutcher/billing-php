<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * One side of a double-entry posting: a positive {@see Money} amount debited or
 * credited to an {@see AccountReference}. Direction is carried by {@see $side},
 * never by the amount's sign — a line's amount is always strictly positive so
 * the zero-balance invariant of a {@see JournalEntry} is unambiguous.
 */
final readonly class JournalLine
{
    private function __construct(
        public AccountReference $account,
        public Money $amount,
        public JournalSide $side,
    ) {
        if (!$amount->isPositive()) {
            throw new InvalidArgumentException('A journal line amount must be strictly positive.');
        }
    }

    public static function debit(AccountReference $account, Money $amount): self
    {
        return new self($account, $amount, JournalSide::Debit);
    }

    public static function credit(AccountReference $account, Money $amount): self
    {
        return new self($account, $amount, JournalSide::Credit);
    }

    public function isDebit(): bool
    {
        return $this->side === JournalSide::Debit;
    }

    public function isCredit(): bool
    {
        return $this->side === JournalSide::Credit;
    }
}
