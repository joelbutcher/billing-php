<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Builds the single {@see Transaction} fact a **succeeded** refund contributes to
 * the ledger — and only a succeeded one. A failed refund moves no money, so it
 * produces no Transaction; this factory is never called for it.
 *
 * The fact is linked to the originating charge {@see ExternalRef} on either route,
 * and stamped with {@see ProvenanceType::Refund} provenance carrying the
 * {@see RefundId}, so the ledger fact traces back to the refund that produced it
 * without the Ledger context depending on the Refunds identity type.
 *
 * The {@see RefundDestination} chooses the transaction type, and with it the
 * contra side the type posts against — which is the whole accounting
 * difference between the two routes; see {@see self::typeFor()}.
 */
final class RefundTransactionFactory
{
    /**
     * @param list<TaxTotal> $taxes the tax the refund stated inside `$amount`, already checked
     *                              against the line it reverses; none for an untaxed refund
     */
    public static function forSucceededRefund(
        RefundId $refundId,
        RefundDestination $destination,
        ExternalRef $charge,
        Money $amount,
        TransactionId $transactionId,
        Instant $occurredAt,
        array $taxes = [],
    ): Transaction {
        return new Transaction(
            $transactionId,
            self::typeFor($destination),
            $amount,
            $charge,
            new Provenance(ProvenanceType::Refund, $refundId->value),
            $occurredAt,
            $taxes,
        );
    }

    /**
     * The {@see RefundReversal} a reversed gateway refund contributes: the refund taken
     * back out of the books, linked to the same charge and stamped with the same refund
     * provenance. It carries the tax the refund relieved, so that tax is owed again.
     *
     * @param list<TaxTotal> $taxes the tax the refund stated; none for an untaxed refund
     */
    public static function forReversedRefund(
        RefundId $refundId,
        ExternalRef $charge,
        Money $amount,
        TransactionId $transactionId,
        Instant $reversedAt,
        array $taxes = [],
    ): Transaction {
        return new Transaction(
            $transactionId,
            new RefundReversal(),
            $amount,
            $charge,
            new Provenance(ProvenanceType::Refund, $refundId->value),
            $reversedAt,
            $taxes,
        );
    }

    /**
     * A gateway refund is a {@see Refund}: the money goes back the way it came,
     * so it posts out of the same `gateway_clearing:{provider}` the charge
     * cleared into.
     *
     * A refund onto stored balance is a {@see RefundToBalance} instead: nothing
     * leaves the bank, so income is reversed against a liability to the customer
     * (`Dr refunds / Cr customer_balance:internal`). Posting it as a plain Refund
     * would take money out of a clearing account that never paid it.
     *
     * Both types reverse a supply, so both carry the tax the refund stated
     * ({@see \JoelButcher\Billing\Core\Refunds\Command\RequestRefund::$taxes}) and post it against `tax_liability:{code}`,
     * with only the net against `refunds`. A refund that stated no tax posts its
     * gross whole against `refunds`, which is right for an untaxed supply;
     * {@see \JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy} shows how each
     * posts.
     */
    private static function typeFor(RefundDestination $destination): TransactionType
    {
        return match ($destination) {
            RefundDestination::Gateway => new Refund(),
            RefundDestination::CustomerBalance => new RefundToBalance(),
        };
    }
}
