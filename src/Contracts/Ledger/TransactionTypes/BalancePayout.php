<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Unused stored balance paid back to the customer through the gateway, such as
 * a prepaid balance withdrawn to the card that topped it up. Dr
 * `customer_balance:{residency}` / Cr `gateway_clearing:{provider}`: the debt to
 * the customer falls and the gateway pays it out of what it holds.
 *
 * It repays a liability, so neither income nor receivables move. That is what
 * separates it from {@see Refund}, which reverses income for something the
 * customer was charged for, and from {@see BalanceDebit}, which spends the
 * balance against a receivable. It carries no tax.
 */
final readonly class BalancePayout implements TransactionType
{
    public function wireName(): string
    {
        return 'balance_payout';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->customerBalance(), $context->gatewayClearing());
    }
}
