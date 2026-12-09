<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * How far a payment-compensation saga has got with one dispute episode.
 * Backing values are stable because {@see PaymentCompensationState} is persisted
 * through a {@see ProcessStateStore}.
 *
 * There is deliberately no terminal case. A dispute resolved in the merchant's favour
 * restores the payment to the settled state it was disputed from, and the Payment
 * lifecycle allows `Captured`/`Confirmed` to be disputed again — so the flow is a **loop**
 * that returns to {@see self::Watching}, not a line that ends.
 */
enum PaymentCompensationPhase: string
{
    /**
     * No dispute is open. Reached before the first one and again after each is resolved,
     * which is what makes the saga reusable for a later episode on the same payment.
     */
    case Watching = 'watching';

    /**
     * A reversal is out and its acknowledgement is outstanding. The saga is deliberately
     * still live: Allocation bounds a reversal by its own stream and may apply less than
     * was asked, and a saga that had already finished could not notice.
     */
    case Reversing = 'reversing';

    /**
     * The Allocation stream confirmed the reversal, and the dispute is still open. A
     * dispute lost stays here for good — a loss produces no further fact, because the
     * reversal already stands.
     */
    case Reversed = 'reversed';

    /**
     * The dispute was resolved in the merchant's favour, so the money is coming back: a
     * re-allocation is out and its acknowledgement is outstanding. Only when that lands is
     * the episode really over.
     */
    case Restoring = 'restoring';
}
