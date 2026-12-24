<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;

/**
 * The gateway's processing fee. Dr `gateway_fees:{provider}` / Cr
 * `gateway_clearing:{provider}`: the gateway kept it out of what it holds.
 */
final readonly class Fee implements TransactionType
{
    public function wireName(): string
    {
        return 'fee';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->gatewayFees(), $context->gatewayClearing());
    }
}
