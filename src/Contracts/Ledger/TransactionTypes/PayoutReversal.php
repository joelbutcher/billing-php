<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Money the gateway pulled back out of the business's bank into what it holds.
 * Dr `gateway_clearing:{provider}` / Cr `bank:{ref}` — the {@see Payout} pair,
 * run in reverse.
 *
 * A settlement period whose refunds, chargebacks and fees outweigh its sales
 * settles to a negative payout: the gateway debits the bank rather than paying
 * into it. A payout the bank returned to the gateway moves money along the same
 * two accounts the same way, so it is this type too — the type names the
 * movement, not its cause.
 *
 * The amount recorded is the magnitude; the direction belongs to the type.
 * Recording the magnitude as a {@see Payout} would post a real debit of the bank
 * as a credit and fork the books from the bank statement.
 *
 * The bank is the one the {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting}
 * the poster supplies routes this transaction to — the account a payout of the
 * same currency and provider would have landed in, which is the account the
 * gateway debits.
 */
final readonly class PayoutReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'payout_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see Payout}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new Payout()->forwardPair($context);
    }
}
