<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;

final class PaymentVoided implements SerializablePayload
{
    public function __construct(
        public readonly ExternalRef $authorization,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['authorization' => PaymentsPayloads::externalRef($this->authorization)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PaymentsPayloads::externalRefFrom($payload['authorization'] ?? null));
    }
}
