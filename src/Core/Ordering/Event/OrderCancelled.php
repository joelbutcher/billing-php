<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * The Order was cancelled from Drafted or from Placed with nothing captured.
 */
final class OrderCancelled implements SerializablePayload
{
    /**
     * @return array{}
     */
    public function toPayload(): array
    {
        return [];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static();
    }
}
