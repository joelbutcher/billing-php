<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * The statement declared a net of exactly zero, so no money moved and there is no
 * transaction to book. This marker records that the net was seen and was nil, so a
 * statement stream never ends without saying what became of its net. It has no payload.
 */
final class LenderStatementNettedToZero implements SerializablePayload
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
