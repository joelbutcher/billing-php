<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * An earlier {@see BalanceAppliedToOrder} was reversed, typically because the
 * allocation it funded was undone on a refund or chargeback. The original fact
 * stays in history; this one restores `$amount` to the balance.
 */
final class BalanceApplicationReversed implements SerializablePayload
{
    public function __construct(
        public readonly OrderId $orderId,
        public readonly Money $amount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order_id' => CustomerBalancePayloads::orderId($this->orderId),
            'amount' => PayloadValues::money($this->amount),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::orderIdFrom($payload['order_id'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
        );
    }
}
