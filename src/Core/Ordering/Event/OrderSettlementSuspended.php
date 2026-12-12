<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * Settlement of the Order was suspended, typically while third-party financing
 * is in flight. A marker fact with no payload — the reason lives in the process
 * manager that emitted it.
 */
final class OrderSettlementSuspended implements SerializablePayload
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
