<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * The fee a settlement report line states, produced as an immutable
 * {@see Transaction} fact carrying settlement provenance: a {@see Fee} for a fee
 * the gateway kept, a {@see FeeReversal} for one it handed back. One event for
 * both, because the transaction's own type already says which way the money
 * moved and is stored with it — a second event name would carry nothing the
 * type does not.
 */
final class SettlementFeeRecorded implements SerializablePayload
{
    public function __construct(
        public readonly Transaction $transaction,
    ) {
        if (!$transaction->type instanceof Fee && !$transaction->type instanceof FeeReversal) {
            throw new InvalidArgumentException('A settlement fee event must carry a fee or fee reversal transaction.');
        }

        if ($transaction->provenance->type !== ProvenanceType::Settlement) {
            throw new InvalidArgumentException('A settlement fee event must carry settlement provenance.');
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
