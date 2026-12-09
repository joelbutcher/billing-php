<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Core\Allocation\AllocationPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * A funding source offered more than the obligation could absorb, and `$excess`
 * is exactly the amount left over.
 *
 * The money has already arrived, so the core records the excess rather than
 * refusing it or dropping it, and does nothing more. Disposing of it is yours:
 * refund it, or credit it to the customer's balance as
 * {@see \JoelButcher\Billing\Contracts\CustomerBalance\CreditSource::Overpayment}.
 */
final class AllocationOverpaymentDetected implements SerializablePayload
{
    public function __construct(
        public readonly FundingSourceRef $source,
        public readonly Money $excess,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'source' => AllocationPayloads::fundingSourceRef($this->source),
            'excess' => PayloadValues::money($this->excess),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            AllocationPayloads::fundingSourceRefFrom($payload['source'] ?? null),
            PayloadValues::moneyFrom($payload['excess'] ?? null),
        );
    }
}
