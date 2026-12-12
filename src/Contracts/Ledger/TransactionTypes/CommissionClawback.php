<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Commission a lender takes back, for example when the customer settles the
 * finance early. Dr `commission_income:{lender}` / Cr `lender_clearing:{lender}`:
 * the income earned from that lender goes down, and the business owes the
 * lender the amount, usually netted from the lender's next settlement.
 *
 * It moves no money for the order: the customer's purchase is still paid for.
 * How much comes back is the lender's figure, which you record as given.
 */
final readonly class CommissionClawback implements TransactionType
{
    public function wireName(): string
    {
        return 'commission_clawback';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->commissionIncome(), $context->lenderClearing());
    }
}
