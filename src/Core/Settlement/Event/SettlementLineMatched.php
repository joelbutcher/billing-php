<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Core\Settlement\SettlementPayloads;

/**
 * A report line was matched to a known Transaction reference. The event carries
 * the FULL line (not just the charge reference) so it is self-contained for
 * downstream consumers and for reports where the same charge settles across
 * several lines. A line that does not match never records this fact — it raises
 * {@see SettlementDiscrepancyDetected} instead; no line is silently dropped.
 */
final class SettlementLineMatched implements SerializablePayload
{
    public function __construct(
        public readonly SettlementLine $line,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return SettlementPayloads::line($this->line);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(SettlementPayloads::lineFrom($payload));
    }
}
