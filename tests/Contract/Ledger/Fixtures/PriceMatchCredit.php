<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;

/**
 * A consumer's own type that reverses part of a taxable sale, so it may carry the
 * tax it relieves. Dr `credit_notes` / Cr `accounts_receivable`.
 */
final readonly class PriceMatchCredit implements ReversesSupply
{
    public function wireName(): string
    {
        return 'x_price_match_credit';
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
