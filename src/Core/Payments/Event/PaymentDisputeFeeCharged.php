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
 * The scheme's fee for a dispute having been raised, charged whether the merchant
 * wins or loses.
 *
 * It is a fact of its own rather than a field on the dispute or its resolution,
 * because that is how it arrives: its own gateway event, with its own reference and
 * its own timing — often at resolution rather than at the claim, and again at each
 * stage of an escalated case. Folding it into either neighbour would force the fee
 * to share an identity with a movement it is not part of, and would cap a payment at
 * one fee.
 *
 * It moves no state. A fee is a cost, not a step in the attempt's lifecycle: the
 * payment is still disputed, or restored, or lost, exactly as it was.
 *
 * The point of recording it here at all is provenance. Left to the settlement side it
 * arrives as an anonymous {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee}
 * on a payout report with its origin lost, pooled into processing cost — and a business
 * that cannot see its dispute cost separately cannot tell whether contesting is worth
 * the effort, nor watch a scheme monitoring programme that is priced off exactly that
 * number.
 */
final class PaymentDisputeFeeCharged implements SerializablePayload
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public readonly Money $fee,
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
            'fee' => PayloadValues::money($this->fee),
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
            PayloadValues::moneyFrom($payload['fee'] ?? null),
            PaymentsPayloads::externalRefFrom($payload['reference'] ?? null),
            Type\non_empty_string()->coerce($payload['gateway_event_id'] ?? null),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
        );
    }
}
