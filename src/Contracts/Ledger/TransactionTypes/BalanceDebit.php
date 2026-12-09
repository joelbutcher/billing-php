<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Stored balance applied against what the customer owes. Dr
 * `customer_balance:{residency}` / Cr `accounts_receivable` — the
 * {@see BalanceCredit} pair, run in reverse.
 */
final readonly class BalanceDebit implements TransactionType
{
    public function wireName(): string
    {
        return 'balance_debit';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see BalanceCredit}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new BalanceCredit()->forwardPair($context);
    }
}
