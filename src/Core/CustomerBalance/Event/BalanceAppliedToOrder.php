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
 * A funding fact: internal balance was applied to an order, lowering the balance
 * by exactly `$amount`.
 *
 * This context refers to the order only by {@see OrderId} and never changes Order
 * or Allocation state itself.
 * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} offers the
 * amount to the order's allocation.
 *
 * `$application` is the identity the application was named by, if it was named. A
 * balance applies each identity once, so a redelivered instruction applies nothing more.
 *
 * `$settlesShortfall` is true when new credit paid part or all of an order the balance
 * could not cover when it was drawn on (see `billing.balance.shortfall_recorded`), rather than an
 * application someone asked for. Applications stored before it existed decode as false.
 */
final class BalanceAppliedToOrder implements SerializablePayload
{
    /**
     * @param non-empty-string|null $application
     */
    public function __construct(
        public readonly OrderId $orderId,
        public readonly Money $amount,
        public readonly ?string $application = null,
        public readonly bool $settlesShortfall = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order_id' => CustomerBalancePayloads::orderId($this->orderId),
            'amount' => PayloadValues::money($this->amount),
            'application' => $this->application,
            'settles_shortfall' => $this->settlesShortfall,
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
            // Applications stored before they could be named carry no identity.
            CustomerBalancePayloads::applicationFrom($payload['application'] ?? null),
            Type\bool()->coerce($payload['settles_shortfall'] ?? false),
        );
    }
}
