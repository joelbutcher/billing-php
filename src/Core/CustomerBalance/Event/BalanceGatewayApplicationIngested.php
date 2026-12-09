<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The provider applied held credit to an invoice on its own, lowering the gateway
 * mirror. `$gatewayEventId` is what makes ingesting the same webhook twice a no-op.
 */
final class BalanceGatewayApplicationIngested implements SerializablePayload
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public readonly Money $amount,
        public readonly ExternalRef $invoice,
        public readonly string $gatewayEventId,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'invoice' => CustomerBalancePayloads::externalRef($this->invoice),
            'gateway_event_id' => $this->gatewayEventId,
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            CustomerBalancePayloads::externalRefFrom($payload['invoice'] ?? null),
            Type\non_empty_string()->coerce($payload['gateway_event_id'] ?? null),
        );
    }
}
