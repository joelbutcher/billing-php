<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;

/**
 * A line on a still-drafted Order was replaced in place with a new priced
 * snapshot carrying the same {@see \JoelButcher\Billing\Contracts\Ordering\LineId}.
 */
final class OrderLineAdjusted implements SerializablePayload
{
    public function __construct(
        public readonly OrderLine $line,
    ) {}

    /**
     * @return array{line: array<string, mixed>}
     */
    public function toPayload(): array
    {
        return ['line' => OrderingPayloads::line($this->line)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(OrderingPayloads::lineFrom($payload['line'] ?? null));
    }
}
