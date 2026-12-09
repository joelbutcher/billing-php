<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Psl\Vec;

final class AllocationOpened implements SerializablePayload
{
    /**
     * @param list<AllocatedAmount> $lineCaps
     */
    public function __construct(
        public readonly OrderId $order,
        public readonly Money $obligationTotal,
        public readonly array $lineCaps,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order' => $this->order->value,
            'obligation_total' => PayloadValues::money($this->obligationTotal),
            'line_caps' => Vec\map($this->lineCaps, AllocationPayloads::allocatedAmount(...)),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            OrderId::fromString(Type\non_empty_string()->coerce($payload['order'] ?? null)),
            PayloadValues::moneyFrom($payload['obligation_total'] ?? null),
            Vec\map(
                Type\vec(Type\mixed())->coerce($payload['line_caps'] ?? null),
                AllocationPayloads::allocatedAmountFrom(...),
            ),
        );
    }
}
