<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A dispute won after its chargeback was raised against the customer. Dr
 * `chargebacks` / Cr `accounts_receivable` — the {@see ChargebackRecovery} pair,
 * run in reverse, for the whole claim. Post it beside the
 * {@see ChargebackReversal} that returns the money to the gateway's clearing.
 */
final readonly class ChargebackRecoveryReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'chargeback_recovery_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see ChargebackRecovery}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new ChargebackRecovery()->forwardPair($context);
    }
}
