<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * A reduction in what the customer still owes because the price was overstated.
 * Dr `credit_notes` / Cr `accounts_receivable`.
 *
 * Use it on a receivable that is still unpaid. A {@see CreditNote} credits the
 * customer's stored balance instead, which suits a sale already paid for. A
 * {@see WriteOff} is not a substitute: it books a bad debt and leaves the tax owed,
 * while a price reduction corrects the sale itself.
 *
 * It {@see ReversesSupply}, so a reduction carrying its per-code tax posts Dr
 * `credit_notes` for the net and Dr `tax_liability:{code}` for each code's tax
 * against Cr `accounts_receivable` for the gross.
 */
final readonly class PriceReduction implements ReversesSupply
{
    public function wireName(): string
    {
        return 'price_reduction';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->creditNotes(), $context->chart->accountsReceivable());
    }
}
