<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * A refund settled onto the customer's stored balance instead of back through
 * the payer's instrument. Dr `refunds` / Cr `customer_balance:{residency}`: no
 * money leaves the bank, income is reversed and a liability to the customer
 * takes its place. Distinct from {@see BalanceCredit}, which debits receivables
 * because the customer's own cash funded it.
 *
 * Like {@see CreditNote} it {@see ReversesSupply}: given its per-code tax it
 * debits `refunds` for the net and `tax_liability:{code}` for the tax. Without a
 * breakdown the whole gross reverses income, which is right only for an untaxed
 * or already-relieved amount. The core's refund flow builds its facts without a
 * breakdown; see {@see \JoelButcher\Billing\Core\Refunds\RefundTransactionFactory}.
 */
final readonly class RefundToBalance implements ReversesSupply
{
    public function wireName(): string
    {
        return 'refund_to_balance';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->refunds(), $context->customerBalance());
    }
}
