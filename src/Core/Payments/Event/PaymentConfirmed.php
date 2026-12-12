<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * A direct-debit collection confirmed by the scheme (T+n days after submission).
 * Like a capture, it mints a
 * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge} and carries
 * the provider's event id for idempotent redelivery.
 */
final class PaymentConfirmed implements SerializablePayload
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public readonly Money $amount,
        public readonly ExternalRef $reference,
        public readonly string $gatewayEventId,
        public readonly Instant $occurredAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'reference' => PaymentsPayloads::externalRef($this->reference),
            'gateway_event_id' => $this->gatewayEventId,
            'occurred_at' => PayloadValues::instant($this->occurredAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            PaymentsPayloads::externalRefFrom($payload['reference'] ?? null),
            Type\non_empty_string()->coerce($payload['gateway_event_id'] ?? null),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
        );
    }
}
