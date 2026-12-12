<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The hold was raised by a further amount — a hotel extending a stay, a car hire
 * adding days, a fuel pump settling above its pre-authorization.
 *
 * Additive rather than absolute: the event records what was *added*, so a stream of
 * increments rebuilds the ceiling without any single event having to agree with the
 * running total. An absolute figure would have to be recomputed against whatever the
 * ceiling happened to be when it was written, and would then overwrite rather than
 * accumulate on replay.
 *
 * In a single-capture programme this is also the only way to capture again once a
 * partial capture has released the residual hold.
 */
final class PaymentAuthorizationIncremented implements SerializablePayload
{
    public function __construct(
        public readonly Money $additionalAmount,
        public readonly ExternalRef $authorization,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'additional_amount' => PayloadValues::money($this->additionalAmount),
            'authorization' => PaymentsPayloads::externalRef($this->authorization),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['additional_amount'] ?? null),
            PaymentsPayloads::externalRefFrom($payload['authorization'] ?? null),
        );
    }
}
