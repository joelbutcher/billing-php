<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The gateway mirror disagreed with what the provider reported or applied. The
 * fact does not change the mirror; it is the signal for you to investigate.
 */
final class BalanceMirrorDiscrepancyDetected implements SerializablePayload
{
    public function __construct(
        public readonly Money $gatewayBalance,
        public readonly Money $mirroredBalance,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'gateway_balance' => PayloadValues::money($this->gatewayBalance),
            'mirrored_balance' => PayloadValues::money($this->mirroredBalance),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['gateway_balance'] ?? null),
            PayloadValues::moneyFrom($payload['mirrored_balance'] ?? null),
        );
    }
}
