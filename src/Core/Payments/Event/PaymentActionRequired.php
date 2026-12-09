<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;

/**
 * The gateway needs the payer to act (3DS challenge, redirect, mandate setup)
 * before the attempt can proceed. Carries the gateway's action reference.
 */
final class PaymentActionRequired implements SerializablePayload
{
    public function __construct(
        public readonly ExternalRef $reference,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['reference' => PaymentsPayloads::externalRef($this->reference)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PaymentsPayloads::externalRefFrom($payload['reference'] ?? null));
    }
}
