<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Builds the {@see Transaction} for moving money between the business's operating
 * account and the account holding money for others. Post it to a
 * {@see \JoelButcher\Billing\Contracts\Ledger\SegregatedAgencyChart}, whose
 * holding basis routing decides which held account it touches.
 *
 * - `$counterparty` is whose money the transfer draws on or tops up: the gateway
 *   whose payouts carry customers' money, or the principal whose money the
 *   business holds as agent. A {@see BasisPerProvider} routes on it, so it decides
 *   which held account the transfer touches.
 * - `$reason` says why the money moved, such as `commission`, `fee`, `excess` or
 *   `shortfall`. It is recorded as the external reference's type, so the books show
 *   why every sum left or entered the money held for others.
 * - `$reference` is the bank transfer's own reference, recorded as the external
 *   reference and as the provenance, since a transfer is something you decide to
 *   make rather than an event the core observed.
 *
 * Record a transfer once the bank confirms it, not when you instruct it: until then
 * the money is still where it was.
 */
final class OperatingTransferTransactionFactory
{
    /**
     * @throws \InvalidArgumentException when the amount is not positive, or the reason or reference is empty
     */
    public static function toOperating(
        TransactionId $transactionId,
        Provider $counterparty,
        Money $amount,
        string $reason,
        string $reference,
        Instant $transferredAt,
    ): Transaction {
        return self::transfer(
            new TransferToOperating(),
            $transactionId,
            $counterparty,
            $amount,
            $reason,
            $reference,
            $transferredAt,
        );
    }

    /**
     * @throws \InvalidArgumentException when the amount is not positive, or the reason or reference is empty
     */
    public static function fromOperating(
        TransactionId $transactionId,
        Provider $counterparty,
        Money $amount,
        string $reason,
        string $reference,
        Instant $transferredAt,
    ): Transaction {
        return self::transfer(
            new TransferFromOperating(),
            $transactionId,
            $counterparty,
            $amount,
            $reason,
            $reference,
            $transferredAt,
        );
    }

    private static function transfer(
        TransactionType $type,
        TransactionId $transactionId,
        Provider $counterparty,
        Money $amount,
        string $reason,
        string $reference,
        Instant $transferredAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            $type,
            $amount,
            new ExternalRef($counterparty, $reason, $reference),
            new Provenance(ProvenanceType::Manual, $reference),
            $transferredAt,
        );
    }
}
