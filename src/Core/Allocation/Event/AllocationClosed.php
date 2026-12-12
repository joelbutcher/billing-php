<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * The order this allocation funds has ended (cancelled or expired), so it takes no more
 * funding. Anything offered afterwards has still reached the merchant, so it is recorded
 * whole as an overpayment for you to refund or credit, never applied to the ended order.
 *
 * What was already allocated stays allocated and can still be reversed.
 */
final class AllocationClosed implements SerializablePayload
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
