<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;

/**
 * A claim on a top-up was resolved, but `PrepaymentChargebackProcess` still does not know
 * which balance the top-up funded, so it can neither recover the claim nor close the
 * episode. A person needs to look.
 *
 * The saga learns the balance from a `billing.balance.credited` that names the payment
 * (`CreditOrigin::prepaymentFor()`). Until one arrives the episode waits, and it never
 * closes on its own: the credit may simply be late, and closing would drop money the
 * scheme took. This usually means the top-up was credited without naming its payment,
 * credited to a balance the provider holds, or never credited at all. Crediting it with
 * `prepaymentFor()` lets the episode run to its end.
 *
 * Raised once for each resolution that arrives while the balance is unknown. {@see $detectedBy}
 * is the identity of the `billing.payment.dispute_resolved` behind it, so you can deduplicate it.
 */
final readonly class TopUpClaimAwaitingBalanceEscalated
{
    /**
     * @param non-empty-string $dispute the gateway event id of the claim that was resolved
     * @param non-empty-string $resolution the gateway event id of the resolution
     */
    public function __construct(
        public PaymentId $payment,
        public string $dispute,
        public DisputeOutcome $outcome,
        public string $resolution,
        public EventId $detectedBy,
    ) {}
}
