<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * A credit was pushed to a provider-held balance, raising the gateway mirror. It
 * carries a {@see CreditOrigin} for the same reason an internal credit does: the
 * mirror is kept apart from the internal balance, but it is still money handed
 * back, so a refund pushed there has to name the refund that authorised it.
 */
final class BalanceGatewayCreditPushed implements SerializablePayload
{
    public function __construct(
        public readonly Money $amount,
        public readonly CreditOrigin $origin,
        public readonly ExternalRef $customer,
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
            'customer' => CustomerBalancePayloads::externalRef($this->customer),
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
            CustomerBalancePayloads::externalRefFrom($payload['customer'] ?? null),
        );
    }
}
