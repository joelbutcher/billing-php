<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;

final class OrderDiscountApplied implements SerializablePayload
{
    public function __construct(
        public readonly DiscountSnapshot $discount,
    ) {}

    /**
     * @return array{discount: array<string, mixed>}
     */
    public function toPayload(): array
    {
        return ['discount' => OrderingPayloads::discount($this->discount)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(OrderingPayloads::discountFrom($payload['discount'] ?? null));
    }
}
