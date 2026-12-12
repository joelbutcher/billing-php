<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * A placed Order missed its payment deadline before being funded and expired.
 */
final class OrderExpired implements SerializablePayload
{
    public function __construct(
        public readonly Instant $expiredAt,
    ) {}

    /**
     * @return array{expired_at: array{second: int, nano: int}}
     */
    public function toPayload(): array
    {
        return ['expired_at' => PayloadValues::instant($this->expiredAt)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PayloadValues::instantFrom($payload['expired_at'] ?? null));
    }
}
