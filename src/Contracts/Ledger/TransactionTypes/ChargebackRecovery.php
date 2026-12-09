<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A chargeback raised against the customer. Dr `accounts_receivable` / Cr
 * `chargebacks`, for the whole claim.
 *
 * A chargeback on a top-up takes back the customer's own prepayment, so it is not
 * the business's loss: this moves it out of `chargebacks` and into what the
 * customer owes. Whatever the customer's balance still holds is then applied
 * against that receivable as an ordinary {@see BalanceDebit}, and the rest stays
 * owed. {@see ChargebackRecoveryReversal} runs this pair the other way when the
 * dispute is won.
 */
final readonly class ChargebackRecovery implements TransactionType
{
    public function wireName(): string
    {
        return 'chargeback_recovery';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->accountsReceivable(), $context->chart->chargebacks());
    }
}
