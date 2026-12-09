<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A receivable written off that is no longer a loss, because the debt behind it went away.
 * Dr `accounts_receivable` / Cr `bad_debt`: the {@see WriteOff} pair, run in reverse.
 *
 * A top-up chargeback's debt written off and then cleared by a won dispute posts it, so
 * `bad_debt` does not keep a loss the business never took. Like a write-off it posts flat.
 */
final readonly class WriteOffReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'write_off_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see WriteOff}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new WriteOff()->forwardPair($context);
    }
}
