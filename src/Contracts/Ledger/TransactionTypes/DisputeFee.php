<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * The scheme's fee for a dispute being raised, charged whether the dispute is
 * won or lost. Dr `dispute_fees:{provider}` / Cr `gateway_clearing:{provider}`.
 *
 * It is modelled apart from {@see Fee} so the cost of disputes never pools into
 * processing cost: the two are separate lines on any real P&L, and scheme
 * monitoring programmes are priced off the dispute one.
 */
final readonly class DisputeFee implements TransactionType
{
    public function wireName(): string
    {
        return 'dispute_fee';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->disputeFees(), $context->gatewayClearing());
    }
}
