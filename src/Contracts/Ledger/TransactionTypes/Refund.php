<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * Money returned to the payer through the gateway. Dr `refunds` / Cr
 * `gateway_clearing:{provider}`: income is reversed and the gateway pays it out
 * of what it holds.
 *
 * It {@see ReversesSupply}: given its per-code tax it debits `refunds` for the
 * net and `tax_liability:{code}` for the tax. Without a breakdown the whole gross
 * reverses income, which is right only for an untaxed or already-relieved
 * amount. The core's refund flow builds its facts without a breakdown; see
 * {@see \JoelButcher\Billing\Core\Refunds\RefundTransactionFactory}.
 */
final readonly class Refund implements ReversesSupply
{
    public function wireName(): string
    {
        return 'refund';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->refunds(), $context->gatewayClearing());
    }
}
