<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use DomainException;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;

/**
 * Decides what {@see OrderSettlementProcess} does when you suspend or resume an order's
 * settlement, or when a lender's advance for the order lands.
 *
 * Suspending and resuming are yours to decide, typically while a lender considers finance for
 * the order: you call `suspendSettlement()` and `resumeSettlement()` on the order, and the saga
 * follows the facts they record, newest first by the order's stream version. It never suspends
 * or resumes anything itself, and it never asks the customer for another way to pay because you
 * resumed.
 */
final class SettlementSuspension
{
    /**
     * Whether a resume re-arms the payment deadline in this phase: while the process is still
     * collecting, or waiting for an advance's allocation. Once the order is paid, expiring or
     * final, there is nothing left to collect.
     */
    public static function rearms(SettlementPhase $phase): bool
    {
        return $phase === SettlementPhase::Collecting || $phase === SettlementPhase::AwaitingAllocation;
    }

    /**
     * `billing.lender_advance.funded` hands the order to Allocation while the saga is collecting, suspended
     * or not. Once the order is paid, expiring or final, the advance is just money Allocation caps
     * or spills.
     */
    public static function awaitsAllocation(SettlementPhase $phase): bool
    {
        return $phase === SettlementPhase::Collecting;
    }

    /**
     * When the reinstated payment deadline falls.
     *
     * Measured from the resume instant, never from the original placement: days may have passed
     * while settlement was suspended, and an order that resumes with an already-expired deadline
     * would expire the moment you resume it. The instant comes from the message being handled,
     * so a replay reproduces the same deadline.
     *
     * @throws DomainException when the window is not strictly positive
     */
    public static function resumeDeadlineAt(Instant $resumedAt, Duration $window): Instant
    {
        if (!$window->isPositive()) {
            throw new DomainException('A reinstated payment window must be strictly positive.');
        }

        return $resumedAt->plus($window);
    }
}
