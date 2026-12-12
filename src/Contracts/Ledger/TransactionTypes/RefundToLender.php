<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * Part of a supply a lender paid for, undone and given back to the lender rather
 * than to the customer: a withdrawal from finance, a cancelled order, a
 * cancellation refund. Dr `refunds` / Cr `lender_clearing:{lender}`: income is reversed and
 * the business owes the lender what the advance paid for it.
 *
 * It {@see ReversesSupply}: give it the per-code tax you are giving back and the
 * posting relieves exactly that from `tax_liability:{code}`. The core never works
 * out that tax. On an agency chart, decide it on the placement like any
 * other reversal, so the onward share, the fee and the commission each give back
 * their part.
 *
 * Use it when the sale itself is undone. When the sale stands and the lender
 * pushes a loss back to you, that is a {@see AdvanceClawback}.
 */
final readonly class RefundToLender implements ReversesSupply
{
    public function wireName(): string
    {
        return 'refund_to_lender';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->refunds(), $context->lenderClearing());
    }
}
