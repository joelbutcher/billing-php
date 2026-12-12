<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The balance could not cover `$amount` of an order when it was drawn on, and now holds
 * that much as an outstanding claim against the order.
 *
 * While the balance settles shortfalls from credit, each later credit pays open claims in
 * `$sequence` order, oldest first, by recording `billing.balance.applied_to_order` with
 * `settles_shortfall` set. A claim closes when it is paid in full, or when
 * `billing.balance.shortfall_released` gives up what is left of it. One claim per order.
 */
final class BalanceShortfallRecorded implements SerializablePayload
{
    /**
     * @param positive-int $sequence the claim's place among every claim this balance has recorded, from 1
     */
    public function __construct(
        public readonly OrderId $orderId,
        public readonly Money $amount,
        public readonly int $sequence,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order_id' => CustomerBalancePayloads::orderId($this->orderId),
            'amount' => PayloadValues::money($this->amount),
            'sequence' => $this->sequence,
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
            Type\positive_int()->coerce($payload['sequence'] ?? null),
        );
    }
}
