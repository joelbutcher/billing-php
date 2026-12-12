<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * What an order still owes, given up because the business chose not to collect it.
 * Dr `waivers` / Cr `accounts_receivable`. When to waive is the consumer's decision.
 *
 * It is a decision, where a {@see WriteOff} is a failure: a write-off books what you
 * tried and could not collect as `bad_debt`, so a bad-debt ratio stays a measure of
 * collection. A waiver lands in its own `waivers` expense, so the two never mix.
 *
 * Like a write-off it is not a {@see PriceReduction}: the sale stands, so its tax stays owed.
 */
final readonly class ShortfallWaiver implements TransactionType
{
    public function wireName(): string
    {
        return 'shortfall_waiver';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->waivers(), $context->chart->accountsReceivable());
    }
}
