<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

final class OrderMarkedPartiallyPaid implements SerializablePayload
{
    public function __construct(
        public readonly Money $amountAllocated,
    ) {}

    /**
     * @return array{amount_allocated: array{amount: non-empty-string, currency: non-empty-string}}
     */
    public function toPayload(): array
    {
        return ['amount_allocated' => PayloadValues::money($this->amountAllocated)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PayloadValues::moneyFrom($payload['amount_allocated'] ?? null));
    }
}
