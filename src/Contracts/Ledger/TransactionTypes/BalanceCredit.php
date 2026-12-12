<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * The customer's own money stored on their balance — an overpayment or a
 * prepayment. Dr `accounts_receivable` / Cr `customer_balance:{residency}`:
 * contra to receivables, because the customer funded it.
 * {@see BalanceDebit} is this pair run the other way.
 */
final readonly class BalanceCredit implements TransactionType
{
    public function wireName(): string
    {
        return 'balance_credit';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->accountsReceivable(), $context->customerBalance());
    }
}
