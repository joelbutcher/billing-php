<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * Part of the hold was handed back without ending the attempt.
 *
 * Distinct from {@see PaymentVoided}, and the distinction is the point: a void releases
 * the whole hold and makes the attempt terminal, while this releases only undrawn
 * head-room and leaves the attempt exactly where it was. The classic case is the
 * residual after a partial capture — the captured money stands, and the rest goes back
 * to the cardholder's available balance instead of sitting on it until the authorization
 * lapses.
 *
 * Only the undrawn part can be given back, so this never reaches money that has already
 * moved. That would be a refund.
 */
final class PaymentAuthorizationReversed implements SerializablePayload
{
    public function __construct(
        public readonly Money $amount,
        public readonly ExternalRef $authorization,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'authorization' => PaymentsPayloads::externalRef($this->authorization),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            PaymentsPayloads::externalRefFrom($payload['authorization'] ?? null),
        );
    }
}
