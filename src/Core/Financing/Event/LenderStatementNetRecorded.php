<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * The net the lender declared, booked as an immutable {@see Transaction} fact: a
 * `lender_settlement` when the lender pays the business, a `lender_payment` when the
 * business pays the lender. The transaction's own type already says which way the money
 * moved and is stored with it, so one event serves both directions. It is recorded
 * whatever the discrepancies say, because that money really moved.
 *
 * The constructor refuses any other transaction type or provenance. {@see fromPayload()} goes
 * through it, so a stored payload that breaks either rule fails to decode rather than
 * replaying as a net the statement never booked.
 */
final class LenderStatementNetRecorded implements SerializablePayload
{
    public function __construct(
        public readonly Transaction $transaction,
    ) {
        if (!$transaction->type instanceof LenderSettlement && !$transaction->type instanceof LenderPayment) {
            throw new InvalidArgumentException(
                'A lender statement net event must carry a lender settlement or lender payment transaction.',
            );
        }

        if ($transaction->provenance->type !== ProvenanceType::LenderStatement) {
            throw new InvalidArgumentException('A lender statement net event must carry lender statement provenance.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LedgerPayload::transaction($this->transaction);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::transactionFrom($payload));
    }
}
