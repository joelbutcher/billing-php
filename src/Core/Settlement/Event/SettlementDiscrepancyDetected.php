<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Core\Settlement\SettlementPayloads;

/**
 * The settlement report and the ledger disagree: an unmatched line, an amount
 * mismatch, a declared payout the lines do not add up to, or a ledger transaction
 * the report left unsettled. This is the control the Settlement context exists
 * for. The disagreement is raised, never resolved here;
 * {@see \JoelButcher\Billing\Core\Process\SettlementReconciliationProcess}
 * escalates it, and the event carries everything needed to investigate without
 * re-reading the report.
 */
final class SettlementDiscrepancyDetected implements SerializablePayload
{
    public function __construct(
        public readonly SettlementDiscrepancy $discrepancy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return SettlementPayloads::discrepancy($this->discrepancy);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(SettlementPayloads::discrepancyFrom($payload));
    }
}
