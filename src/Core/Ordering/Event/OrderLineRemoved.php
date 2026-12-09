<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use Psl\Type;

/**
 * A line was removed from a still-drafted Order.
 */
final class OrderLineRemoved implements SerializablePayload
{
    public function __construct(
        public readonly LineId $lineId,
    ) {}

    /**
     * @return array{line_id: non-empty-string}
     */
    public function toPayload(): array
    {
        return ['line_id' => $this->lineId->value];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LineId::fromString(Type\non_empty_string()->coerce($payload['line_id'] ?? null)));
    }
}
