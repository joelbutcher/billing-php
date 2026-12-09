<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

/**
 * How a dispute ended. Both outcomes are facts the scheme sends; neither is a
 * default, which is why {@see \JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved}
 * requires one rather than assuming a win.
 *
 * Backing values are permanent wire identifiers: they are stored inside the
 * resolution's event payload, so renaming a case would silently re-read every
 * stored loss as a win.
 */
enum DisputeOutcome: string
{
    /**
     * The scheme decided for the merchant. The reversal is undone, the money comes
     * back, and the attempt returns to the settled state it was disputed from — which
     * the Payment lifecycle permits to be disputed again.
     */
    case Won = 'won';

    /**
     * The scheme decided for the payer, or the merchant did not contest. This is the
     * more common ending, and it is **terminal**: the money stays reversed, so there is
     * no settled state to go back to and nothing further can happen to the attempt.
     * Recovering the amount is a fresh collection against the customer, not a change to
     * this one.
     */
    case Lost = 'lost';
}
