<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;

/**
 * A top-up was charged back while an earlier claim on it was still unresolved, so the
 * new claim was not taken on, and a person needs to look.
 *
 * A dispute resolution names no dispute, so `PrepaymentChargebackProcess` matches each one to
 * the most recent claim. That is only sound while each claim is resolved before the next
 * is made, which the Payment lifecycle guarantees: a disputed payment cannot be disputed
 * again until it is resolved. A claim that breaks this is escalated rather than queued,
 * because queuing it would let the earlier claim's win or loss be credited to it. Nothing
 * is recovered and no `PaymentChargedBack` is raised for it; deciding what the claim
 * means is yours.
 *
 * {@see $detectedBy} is the identity of the `billing.payment.disputed` event behind it, so you can
 * deduplicate the alert if you receive it more than once.
 */
final readonly class OverlappingTopUpClaimEscalated
{
    /**
     * @param non-empty-string $dispute the gateway event id of the claim that was not taken on
     * @param non-empty-string $unresolvedDispute the gateway event id of the earlier claim still unresolved
     */
    public function __construct(
        public PaymentId $payment,
        public string $dispute,
        public Money $claim,
        public Instant $disputedAt,
        public string $unresolvedDispute,
        public EventId $detectedBy,
    ) {}
}
