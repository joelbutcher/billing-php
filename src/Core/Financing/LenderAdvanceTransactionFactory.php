<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Builds the ledger {@see Transaction} for each money fact on a lender advance, with the
 * advance as its provenance. The aggregate calls it when applying its events, and the
 * reference's provider is the lender, so every posting reaches that lender's
 * `lender_clearing` account.
 */
final class LenderAdvanceTransactionFactory
{
    public static function forAdvance(
        LenderAdvanceId $advanceId,
        ExternalRef $advance,
        Money $amount,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return self::fact($advanceId, new LenderAdvance(), $amount, $advance, $transactionId, $occurredAt);
    }

    public static function forCommission(
        LenderAdvanceId $advanceId,
        ExternalRef $commission,
        Money $amount,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return self::fact($advanceId, new Commission(), $amount, $commission, $transactionId, $occurredAt);
    }

    public static function forCommissionClawback(
        LenderAdvanceId $advanceId,
        ExternalRef $clawback,
        Money $amount,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return self::fact($advanceId, new CommissionClawback(), $amount, $clawback, $transactionId, $occurredAt);
    }

    public static function forClawback(
        LenderAdvanceId $advanceId,
        ExternalRef $clawback,
        Money $amount,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return self::fact($advanceId, new AdvanceClawback(), $amount, $clawback, $transactionId, $occurredAt);
    }

    /**
     * @param list<TaxTotal> $taxes the tax inside `$gross`, as you stated it
     */
    public static function forRefundToLender(
        LenderAdvanceId $advanceId,
        ExternalRef $refund,
        Money $gross,
        array $taxes,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return self::fact($advanceId, new RefundToLender(), $gross, $refund, $transactionId, $occurredAt, $taxes);
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function fact(
        LenderAdvanceId $advanceId,
        TransactionType $type,
        Money $amount,
        ExternalRef $ref,
        TransactionId $transactionId,
        Instant $occurredAt,
        array $taxes = [],
    ): Transaction {
        return new Transaction(
            $transactionId,
            $type,
            $amount,
            $ref,
            new Provenance(ProvenanceType::LenderAdvance, $advanceId->value),
            $occurredAt,
            $taxes,
        );
    }
}
