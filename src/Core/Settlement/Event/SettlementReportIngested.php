<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Core\Settlement\SettlementPayloads;

/**
 * A gateway payout/settlement report entered the core — the fact that seeds a
 * Settlement aggregate and starts its reconciliation. It snapshots the FULL
 * translated report (payout reference, declared amount, every line) so the audit
 * trail records exactly what the gateway claimed, independent of what later
 * matched.
 */
final class SettlementReportIngested implements SerializablePayload
{
    public function __construct(
        public readonly SettlementReport $report,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return SettlementPayloads::report($this->report);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(SettlementPayloads::reportFrom($payload));
    }
}
