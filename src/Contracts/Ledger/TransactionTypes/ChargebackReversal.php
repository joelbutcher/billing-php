<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A dispute the business won: the scheme returning what a {@see Chargeback} took.
 * Dr `gateway_clearing:{provider}` / Cr `chargebacks` — the chargeback's pair,
 * run in reverse.
 */
final readonly class ChargebackReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'chargeback_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see Chargeback}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new Chargeback()->forwardPair($context);
    }
}
