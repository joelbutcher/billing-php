<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Core\Allocation\AllocationPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

final class AllocationRecorded implements SerializablePayload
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
