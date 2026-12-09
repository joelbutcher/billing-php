<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * The gateway paying what it holds into the business's bank. Dr `bank:{ref}` /
 * Cr `gateway_clearing:{provider}`, the bank resolved per payout by the
 * {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting} the poster supplies.
 */
final readonly class Payout implements TransactionType
{
    public function wireName(): string
    {
        return 'payout';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->payoutBank(), $context->gatewayClearing());
    }
}
