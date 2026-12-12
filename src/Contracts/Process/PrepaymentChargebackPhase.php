<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * How far a top-up chargeback saga has got. Backing values are stable because
 * {@see PrepaymentChargebackState} is persisted through a {@see ProcessStateStore}.
 *
 * Like {@see PaymentCompensationPhase} it has no terminal case: a won dispute can be
 * followed by another claim on the same payment, so each episode ends by returning to
 * {@see self::Watching}.
 */
enum PrepaymentChargebackPhase: string
{
    /** Nothing is known yet, or the payment funds an order and is not a top-up. */
    case Unstarted = 'unstarted';

    /** The payment is a top-up and no claim is open. */
    case Watching = 'watching';

    /** The scheme has made a claim, but the balance the top-up funded is not known yet. */
    case AwaitingBalance = 'awaiting_balance';

    /** The recovery has been commanded and the balance has not acknowledged it yet. */
    case Recovering = 'recovering';

    /** The balance has recorded the recovery, and the dispute is still open. */
    case Recovered = 'recovered';

    /** The dispute was won, and the restoration has been commanded but not acknowledged. */
    case Restoring = 'restoring';
}
