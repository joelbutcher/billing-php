<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;

/**
 * A direct-debit collection was submitted to the scheme (mandate family). The
 * gateway ack means "submitted" only — confirmation or late failure arrives
 * later via webhook. Carries the gateway's collection reference.
 */
final class PaymentSubmitted implements SerializablePayload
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
