<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * A confirmed {@see Transaction} fact was recorded on the ledger. This is the
 * event downstream contexts (Allocation, your projections, the sagas) react to.
 * Its serialized name, `billing.ledger.transaction_recorded`, is shared across contexts and
 * permanent.
 */
final class TransactionRecorded implements SerializablePayload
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
