<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * How far one refund has got. Backing values are stable because
 * {@see RefundCoordinationState} is persisted through a {@see ProcessStateStore}.
 */
enum RefundOutcome: string
{
    /** Requested, and the gateway has yet to say anything either way. */
    case Requested = 'requested';

    /**
     * The gateway paid it out and a reversal is with Allocation, unacknowledged. The
     * refund is deliberately not finished: Allocation bounds a reversal by its own stream
     * and may apply less than was asked.
     */
    case Reversing = 'reversing';

    /** The Allocation stream confirmed the reversal. */
    case Settled = 'settled';

    /** The gateway refused it, so no money moved and nothing was reversed. */
    case Failed = 'failed';

    /**
     * The provider reversed the refund after it settled, so the money is back with the
     * merchant, and what the refund took out of the allocation is being offered back,
     * unacknowledged.
     */
    case Restoring = 'restoring';

    /** The provider reversed the refund and the restored allocation has been accounted for. */
    case Reversed = 'reversed';
}
