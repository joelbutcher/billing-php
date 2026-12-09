<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use Psl\Type;

final class PaymentFailed implements SerializablePayload
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public readonly GatewayError $error,
        public readonly string $gatewayEventId,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'error' => PaymentsPayloads::gatewayError($this->error),
            'gateway_event_id' => $this->gatewayEventId,
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PaymentsPayloads::gatewayErrorFrom($payload['error'] ?? null),
            Type\non_empty_string()->coerce($payload['gateway_event_id'] ?? null),
        );
    }
}
