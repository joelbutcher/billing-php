<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Core\Financing\LenderStatementPayloads;

/**
 * The lender statement and the ledger disagree: a line no known transaction accounts for, a
 * line stating a different amount than the ledger recorded, or a net its own lines do not
 * add up to. The disagreement is raised, never resolved here, and the event carries the
 * figures on both sides so whoever investigates need not re-read the statement.
 */
final class LenderStatementDiscrepancyDetected implements SerializablePayload
{
    public function __construct(
        public readonly LenderStatementDiscrepancy $discrepancy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LenderStatementPayloads::discrepancy($this->discrepancy);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LenderStatementPayloads::discrepancyFrom($payload));
    }
}
