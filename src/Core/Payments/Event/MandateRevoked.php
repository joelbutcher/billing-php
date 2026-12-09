<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * The held mandate reference was revoked; no active mandate remains. An empty
 * marker event — the fact of revocation is all that is recorded.
 */
final class MandateRevoked implements SerializablePayload
{
    /**
     * @return array<string, mixed>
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
