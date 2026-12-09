<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * From now on, new credit on this balance pays what the customer owes before it can be
 * spent anywhere else: chargeback debt first, then each order the balance could not cover
 * when it was drawn on, oldest first. Recorded by
 * {@see \JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot::settleShortfallsFromCredit()}.
 */
final class BalanceShortfallSettlementEnabled implements SerializablePayload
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
