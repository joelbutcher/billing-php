<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A lender's advance settling a receivable on the customer's behalf. Dr
 * `lender_clearing:{lender}` / Cr `accounts_receivable`: the lender, not a
 * gateway, now holds what the customer owed.
 */
final readonly class LenderAdvance implements TransactionType
{
    public function wireName(): string
    {
        return 'lender_advance';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->lenderClearing(), $context->chart->accountsReceivable());
    }
}
