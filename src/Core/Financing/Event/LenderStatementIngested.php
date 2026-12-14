<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Core\Financing\LenderStatementPayloads;

/**
 * A lender statement entered the core, the fact that seeds a LenderStatement aggregate and
 * starts its reconciliation. It snapshots the whole translated statement (the lender's
 * reference, the net it declared and every line) so the audit trail records exactly what
 * the lender claimed, whatever later matched.
 */
final class LenderStatementIngested implements SerializablePayload
{
    public function __construct(
        public readonly LenderStatementReport $report,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LenderStatementPayloads::report($this->report);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LenderStatementPayloads::reportFrom($payload));
    }
}
