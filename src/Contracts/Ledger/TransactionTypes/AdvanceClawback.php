<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A lender clawing back an advance it paid while the sale stands, for example on a
 * default with recourse. Dr `clawbacks` / Cr `lender_clearing:{lender}`:
 * contra-income, owed back to the lender. When the sale itself is undone, use
 * {@see RefundToLender} instead, which also relieves the tax.
 */
final readonly class AdvanceClawback implements TransactionType
{
    public function wireName(): string
    {
        return 'advance_clawback';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->clawbacks(), $context->lenderClearing());
    }
}
