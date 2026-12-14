<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * The net the lender declared, booked as an immutable {@see Transaction} fact: a
 * `lender_settlement` when the lender pays the business, a `lender_payment` when the
 * business pays the lender. The transaction's own type already says which way the money
 * moved and is stored with it, so one event serves both directions. It is recorded
 * whatever the discrepancies say, because that money really moved.
 */
final class LenderStatementNetRecorded implements SerializablePayload
{
    public function __construct(
        public readonly Transaction $transaction,
    ) {}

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
