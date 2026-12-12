<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The scheme has taken money back: a card chargeback, or a Bacs indemnity claim
 * arriving after confirmation. Mints a Chargeback transaction and never rewrites
 * history — the capture stays a fact.
 *
 * ## Why there is no dispute stage on this event
 *
 * A card dispute is multi-stage: chargeback, second presentment (representment),
 * pre-arbitration, arbitration. This event carries no stage, and that is a decision
 * rather than an omission: the core models the money, not the case file.
 *
 * Every stage is expressible in money terms with what is here already, because each
 * stage only ever does one of four things:
 *
 * - takes money — a `billing.payment.disputed` claim,
 * - gives it back — a `billing.payment.dispute_resolved` with {@see DisputeOutcome::Won},
 * - ends the matter — the same event with {@see DisputeOutcome::Lost}, which is terminal,
 * - costs a fee — `billing.payment.dispute_fee_charged`, repeatable, one per stage, each carrying
 *   its own amount, so an arbitration fee differs from a chargeback fee only in size.
 *
 * An escalation is therefore a second claim, not a second stage: the issuer returned
 * the money at representment and took it again at pre-arbitration, which is exactly two
 * claims with a resolution between them. That is why the settled-amount bound refuses to
 * accumulate across claims — see
 * {@see \JoelButcher\Billing\Core\Payments\PaymentAmountPolicy::assertDisputeWithinSettled()}.
 *
 * What is genuinely absent is the case *file*: the stage label, the reason code, the
 * evidence bundle, the scheme's deadline per stage, the compelling-evidence documents.
 * None of it moves money, all of it is provider-shaped, and a consumer that needs it needs
 * far more of it than a framework-agnostic core could usefully hold — it belongs in the
 * consumer's own case management, keyed by the `ExternalRef` this event carries. The one
 * scheme deadline the core does touch, the evidence window, is held by `ChargebackProcess`
 * as a timer and concludes nothing: the core holds no evidence, so it must not decide that
 * a dispute was lost because a clock elapsed.
 */
final class PaymentDisputed implements SerializablePayload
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
