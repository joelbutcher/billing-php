<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use Psl\Type;

/**
 * A dispute ended. Carries the scheme's decision, because the two endings are
 * opposites: a win restores the payment to its pre-dispute settled state, and a
 * loss is terminal with the money still reversed.
 *
 * The outcome is required and has no default on the constructor. Without it, losing
 * — the more common ending — could only be expressed by never resolving at all,
 * leaving the payment `Disputed` forever and indistinguishable from one still being
 * fought; a defaulted outcome would quietly read a loss as a win and put back money
 * that never came back.
 *
 * The gateway event id makes redelivery a no-op.
 */
final class PaymentDisputeResolved implements SerializablePayload
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public readonly DisputeOutcome $outcome,
        public readonly string $gatewayEventId,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'outcome' => PaymentsPayloads::disputeOutcome($this->outcome),
            'gateway_event_id' => $this->gatewayEventId,
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PaymentsPayloads::disputeOutcomeFrom($payload['outcome'] ?? null),
            Type\non_empty_string()->coerce($payload['gateway_event_id'] ?? null),
        );
    }
}
