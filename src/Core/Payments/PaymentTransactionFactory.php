<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;

/**
 * Builds the ledger {@see Transaction} for each Payments event that moves money:
 * a capture or a confirmed collection is a {@see Charge}, a dispute is a
 * {@see Chargeback}, and a dispute fee is a {@see DisputeFee}. Every transaction is
 * provenanced to the payment, so the ledger can always trace it back.
 *
 * The caller supplies the {@see TransactionId} and {@see PaymentId}; nothing here
 * generates an id.
 */
final class PaymentTransactionFactory
{
    public static function fromCaptured(PaymentCaptured $event, TransactionId $id, PaymentId $paymentId): Transaction
    {
        return self::fact($id, new Charge(), $paymentId, $event->amount, $event->reference, $event->occurredAt);
    }

    public static function fromConfirmed(PaymentConfirmed $event, TransactionId $id, PaymentId $paymentId): Transaction
    {
        return self::fact($id, new Charge(), $paymentId, $event->amount, $event->reference, $event->occurredAt);
    }

    public static function fromDisputed(PaymentDisputed $event, TransactionId $id, PaymentId $paymentId): Transaction
    {
        return self::fact($id, new Chargeback(), $paymentId, $event->amount, $event->reference, $event->occurredAt);
    }

    /**
     * The scheme's dispute fee, kept as a {@see DisputeFee} rather than a plain
     * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee} so it
     * posts to `dispute_fees:{provider}` and never pools into processing cost —
     * and provenanced to the payment, so the cost of a dispute can always be
     * traced to the charge that caused it.
     */
    public static function fromDisputeFeeCharged(
        PaymentDisputeFeeCharged $event,
        TransactionId $id,
        PaymentId $paymentId,
    ): Transaction {
        return self::fact($id, new DisputeFee(), $paymentId, $event->fee, $event->reference, $event->occurredAt);
    }

    private static function fact(
        TransactionId $id,
        TransactionType $type,
        PaymentId $paymentId,
        Money $money,
        ExternalRef $reference,
        Instant $occurredAt,
    ): Transaction {
        return new Transaction(
            $id,
            $type,
            $money,
            $reference,
            new Provenance(ProvenanceType::Payment, $paymentId->value),
            $occurredAt,
        );
    }
}
