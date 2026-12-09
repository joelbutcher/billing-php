<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * New credit on this balance is spendable at once again, and settles nothing. Claims
 * already recorded stay open until their orders are paid some other way or closed.
 * Recorded by
 * {@see \JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot::stopSettlingShortfallsFromCredit()}.
 */
final class BalanceShortfallSettlementDisabled implements SerializablePayload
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
