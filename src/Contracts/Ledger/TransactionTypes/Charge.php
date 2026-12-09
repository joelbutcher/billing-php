<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A captured payment settling a receivable. Dr `gateway_clearing:{provider}` /
 * Cr `accounts_receivable`: the gateway now holds money the customer owed, until
 * it pays it out.
 */
final readonly class Charge implements TransactionType
{
    public function wireName(): string
    {
        return 'charge';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->gatewayClearing(), $context->chart->accountsReceivable());
    }
}
