<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * Every funding source allocated to the Order has been reversed, so nothing is
 * allocated any more and the order falls back to Placed — the state that means
 * "a live obligation with nothing paid against it".
 *
 * There is no amount on this payload because the amount is not a measurement:
 * zero *is* the event. {@see OrderMarkedPartiallyPaid} carries the allocated
 * total because it varies; here it cannot. Recording zero through the partial
 * event instead would name a fully charged-back order `partially_paid` forever,
 * and every collections or dunning read model keyed on that state would treat
 * it as part-funded.
 */
final class OrderMarkedUnpaid implements SerializablePayload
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
