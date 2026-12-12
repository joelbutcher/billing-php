<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\Money\Currency;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;

/**
 * An Order was opened in the Drafted state for a customer, with its origin and
 * uniform currency fixed. Lines and discounts are added by subsequent events.
 */
final class OrderDrafted implements SerializablePayload
{
    public function __construct(
        public readonly CustomerId $customerId,
        public readonly OrderOrigin $origin,
        public readonly Currency $currency,
    ) {}

    /**
     * @return array{customer_id: non-empty-string, origin: non-empty-string, currency: non-empty-string}
     */
    public function toPayload(): array
    {
        return [
            'customer_id' => OrderingPayloads::customerId($this->customerId),
            'origin' => OrderingPayloads::origin($this->origin),
            'currency' => OrderingPayloads::currency($this->currency),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            OrderingPayloads::customerIdFrom($payload['customer_id'] ?? null),
            OrderingPayloads::originFrom($payload['origin'] ?? null),
            OrderingPayloads::currencyFrom($payload['currency'] ?? null),
        );
    }
}
