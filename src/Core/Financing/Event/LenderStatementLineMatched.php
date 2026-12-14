<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Core\Financing\LenderStatementPayloads;

/**
 * A statement line matched what the ledger already knows: its reference is known and its
 * signed figure equals the known facts' sum. The event carries the whole line so it reads on
 * its own, without the ingested snapshot beside it. A line that does not match, whether its
 * reference is unknown or its figure differs, never records this fact: it raises
 * {@see LenderStatementDiscrepancyDetected} instead, so no line is silently dropped.
 */
final class LenderStatementLineMatched implements SerializablePayload
{
    public function __construct(
        public readonly LenderStatementLine $line,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LenderStatementPayloads::line($this->line);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LenderStatementPayloads::lineFrom($payload));
    }
}
