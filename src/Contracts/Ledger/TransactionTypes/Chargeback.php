<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A disputed payment the scheme took back. Dr `chargebacks` / Cr
 * `gateway_clearing:{provider}`. {@see ChargebackReversal} is this pair run the
 * other way.
 */
final readonly class Chargeback implements TransactionType
{
    public function wireName(): string
    {
        return 'chargeback';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->chargebacks(), $context->gatewayClearing());
    }
}
