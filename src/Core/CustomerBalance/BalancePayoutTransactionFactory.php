<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalancePayout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Builds the ledger transaction for paying unused stored balance back to the
 * customer through the gateway.
 *
 * You rarely call it yourself. A withdrawal runs through the customer's balance:
 * `requestWithdrawal()` reserves the money, `submitWithdrawal()` records the
 * gateway's acknowledgement, and once the gateway confirms the refund,
 * `markWithdrawalPaid()` records the outcome and `producedWithdrawalTransaction()`
 * returns this transaction for you to post. If the gateway declines,
 * `failWithdrawal()` puts the reserved money back on the balance and nothing is
 * posted, because nothing was.
 *
 * The gateway's reference for the refund decides which
 * `gateway_clearing:{provider}` account pays the money out.
 */
final class BalancePayoutTransactionFactory
{
    public static function forWithdrawal(
        CustomerBalanceId $balance,
        Money $amount,
        ExternalRef $gatewayRefund,
        TransactionId $transactionId,
        Instant $paidAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new BalancePayout(),
            $amount,
            $gatewayRefund,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $paidAt,
        );
    }

    /**
     * The id a withdrawal's payout is recorded under. It is derived from the balance
     * and the withdrawal, so a redelivered confirmation reaches a ledger that already
     * holds it and cannot post the money twice, while two customers who happen to
     * reuse a withdrawal id still post apart. Each part is percent-encoded, so a
     * separator inside an id cannot make two payouts collide.
     */
    public static function transactionIdFor(CustomerBalanceId $balance, WithdrawalId $withdrawal): TransactionId
    {
        return TransactionId::fromString(
            'balance_payout:' . rawurlencode($balance->value) . ':' . rawurlencode($withdrawal->value),
        );
    }
}
