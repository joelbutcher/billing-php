<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;

final class MandateReferenceAttached implements SerializablePayload
{
    public function __construct(
        public readonly MandateReference $mandate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['mandate' => PaymentsPayloads::mandateReference($this->mandate)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PaymentsPayloads::mandateReferenceFrom($payload['mandate'] ?? null));
    }
}
