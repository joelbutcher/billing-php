<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;

/**
 * A further amount the customer owes for a supply, raised outside an order: a
 * late fee, a usage overage, a surcharge agreed after the sale. Dr
 * `accounts_receivable` / Cr `revenue`.
 *
 * It {@see RecordsSupply}, so a charge carrying its per-code tax posts Dr
 * `accounts_receivable` for the gross against Cr `revenue` for the net and Cr
 * `tax_liability:{code}` for each code's tax. Without a breakdown the gross posts
 * to revenue, which is right only for an untaxed charge.
 *
 * It only ever increases a receivable. To reduce one because the price was wrong,
 * record a {@see PriceReduction}; to give one up as uncollectable, a {@see WriteOff}.
 */
final readonly class AdditionalCharge implements RecordsSupply
{
    public function wireName(): string
    {
        return 'additional_charge';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->accountsReceivable(), $context->chart->revenue());
    }
}
