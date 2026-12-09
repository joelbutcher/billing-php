<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * How far a payment-collection saga has got with the money it exists to bring in.
 * Backing values are stable because {@see PaymentCollectionState} is persisted
 * through a {@see ProcessStateStore}.
 *
 * The three cases separate two questions a single "done" flag would conflate: can
 * more money still arrive, and has the money that already arrived been accounted
 * for? Both have to be answered before a saga may stop — a payment that is fully
 * captured is not finished if Allocation has yet to say what it did with the
 * capture, and a payment whose allocation has settled is not finished if the
 * authorization can still be captured again.
 */
enum PaymentCollectionPhase: string
{
    /**
     * More money may still arrive on this payment — an authorization not yet fully
     * captured, a collection not yet confirmed.
     */
    case Collecting = 'collecting';

    /**
     * Nothing further can come in (fully captured, voided, expired or failed), but an
     * Allocation stream still owes an accounting for what did. The saga is
     * deliberately still live: Allocation caps what it is offered and spills the
     * rest, and a saga that had already finished could not notice.
     */
    case Settling = 'settling';

    /** Inbound is closed and every commanded allocation has been accounted for. */
    case Complete = 'complete';
}
