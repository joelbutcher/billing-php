<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * Money was credited to the internal balance. `$origin` says why and, when the
 * credit settles a refund, which refund, since a refund credit that names none has
 * passed no cumulative-refund cap.
 */
final class BalanceCredited implements SerializablePayload
{
    public function __construct(
        public readonly Money $amount,
        public readonly CreditOrigin $origin,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'source' => CustomerBalancePayloads::creditSource($this->origin->source),
            'refund' => CustomerBalancePayloads::refundOf($this->origin),
            'payment' => CustomerBalancePayloads::paymentOf($this->origin),
            'charge' => CustomerBalancePayloads::chargeOf($this->origin),
            'capture' => CustomerBalancePayloads::captureOf($this->origin),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            CustomerBalancePayloads::creditOriginFrom(
                $payload['source'] ?? null,
                $payload['refund'] ?? null,
                $payload['payment'] ?? null,
                $payload['charge'] ?? null,
                $payload['capture'] ?? null,
            ),
        );
    }
}
