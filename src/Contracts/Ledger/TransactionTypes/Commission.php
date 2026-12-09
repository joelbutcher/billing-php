<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Commission the business earned from a lender. Dr `lender_clearing:{lender}` /
 * Cr `commission_income:{lender}`: the lender owes it, and the income is
 * dimensioned by who it was earned from.
 */
final readonly class Commission implements TransactionType
{
    public function wireName(): string
    {
        return 'commission';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->lenderClearing(), $context->commissionIncome());
    }
}
