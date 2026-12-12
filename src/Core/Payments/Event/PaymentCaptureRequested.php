<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The outbound intent to capture (part of) an authorized hold. It is the
 * instruction sent to the gateway; the money-movement is confirmed later by a
 * {@see PaymentCaptured} webhook and does not change state on its own.
 */
final class PaymentCaptureRequested implements SerializablePayload
{
    public function __construct(
        public readonly Money $amount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['amount' => PayloadValues::money($this->amount)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PayloadValues::moneyFrom($payload['amount'] ?? null));
    }
}
