<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Core\Allocation\AllocationPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * Part of a source's allocation to an obligation (the order, or one of its lines)
 * was undone, on a refund or chargeback. The earlier allocation stays in history;
 * this fact reduces what is covered by `$amount`, so an order that was paid is no
 * longer fully paid.
 */
final class AllocationReversed implements SerializablePayload
{
    public function __construct(
        public readonly FundingSourceRef $source,
        public readonly Money $amount,
        public readonly ObligationRef $obligation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'source' => AllocationPayloads::fundingSourceRef($this->source),
            'amount' => PayloadValues::money($this->amount),
            'obligation' => AllocationPayloads::obligationRef($this->obligation),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            AllocationPayloads::fundingSourceRefFrom($payload['source'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            AllocationPayloads::obligationRefFrom($payload['obligation'] ?? null),
        );
    }
}
