<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * The payout a settlement report declared, produced as an immutable
 * {@see Transaction} fact carrying settlement provenance: a {@see Payout} when
 * the gateway paid into the bank, a {@see PayoutReversal} of the magnitude when a
 * negative payout means it pulled money back out. The amount is the DECLARED
 * payout — the money that actually moved at the bank — recorded even when
 * reconciliation disagrees, because suppressing a real money movement would fork
 * the books from the bank statement; the disagreement itself is a separate
 * {@see SettlementDiscrepancyDetected} fact.
 */
final class SettlementPayoutRecorded implements SerializablePayload
{
    public function __construct(
        public readonly Transaction $transaction,
    ) {
        if (!$transaction->type instanceof Payout && !$transaction->type instanceof PayoutReversal) {
            throw new InvalidArgumentException(
                'A settlement payout event must carry a payout or payout reversal transaction.',
            );
        }

        if ($transaction->provenance->type !== ProvenanceType::Settlement) {
            throw new InvalidArgumentException('A settlement payout event must carry settlement provenance.');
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
