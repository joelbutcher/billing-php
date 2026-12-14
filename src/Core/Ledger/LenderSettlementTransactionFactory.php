<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Builds the {@see Transaction} for a lender paying the business: Dr the bank
 * your posting policy routes it to / Cr `lender_clearing:{lender}`.
 *
 * Record one per receipt in the bank, for the amount that arrived. A lender
 * normally settles many advances in one transfer, net of the commission it takes
 * back and the refunds you owe it, so the amount is not checked against any one
 * advance: the lender's clearing account carries the difference until the next
 * settlement. To reconcile the lender's statement line by line, ingest it as a
 * LenderStatement ({@see \JoelButcher\Billing\Contracts\Financing\LenderStatementAggregateRoot}),
 * which builds the statement's net transaction itself, so don't build a second one here
 * for the same statement.
 *
 * Pass the lender's own reference for the transfer as `$statementReference`. It
 * becomes the external reference, so the receipt can be matched to the bank line,
 * and the provenance, since you record the settlement from the lender's statement
 * rather than from an event the core observed. When the statement is itself a
 * record in the core, pass `$provenance` to point back to it instead.
 *
 * ```php
 * $settlement = LenderSettlementTransactionFactory::forSettlement(
 *     $transactionId, Provider::fromString('acme_lender'), Money::of('970.00', 'GBP'), 'STMT-2026-11', $receivedAt,
 * );
 * ```
 */
final class LenderSettlementTransactionFactory
{
    /**
     * @throws \InvalidArgumentException when the amount is not positive or the statement reference is empty
     */
    public static function forSettlement(
        TransactionId $transactionId,
        Provider $lender,
        Money $amount,
        string $statementReference,
        Instant $receivedAt,
        ?Provenance $provenance = null,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new LenderSettlement(),
            $amount,
            new ExternalRef($lender, 'lender_settlement', $statementReference),
            $provenance ?? new Provenance(ProvenanceType::Manual, $statementReference),
            $receivedAt,
        );
    }

    /**
     * The mirror of {@see forSettlement()}: the business paying the lender what it
     * owes, Dr `lender_clearing:{lender}` / Cr the bank your posting policy routes
     * it to. Record it when `lender_clearing:{lender}` is negative, the lender
     * having taken back or been refunded more than it has paid.
     *
     * `$amount` is what left the bank, always positive. Pass the lender's own
     * reference for the transfer as `$statementReference`, as for a settlement. To
     * book a statement whose net may run either way, use {@see LenderStatementNet}.
     *
     * @throws \InvalidArgumentException when the amount is not positive or the statement reference is empty
     */
    public static function forPayment(
        TransactionId $transactionId,
        Provider $lender,
        Money $amount,
        string $statementReference,
        Instant $paidAt,
        ?Provenance $provenance = null,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new LenderPayment(),
            $amount,
            new ExternalRef($lender, 'lender_payment', $statementReference),
            $provenance ?? new Provenance(ProvenanceType::Manual, $statementReference),
            $paidAt,
        );
    }
}
