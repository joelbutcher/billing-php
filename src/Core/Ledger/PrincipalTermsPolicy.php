<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use DomainException;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;

/**
 * Decides a principal's terms: whether a change may be recorded, and how a tax
 * code was settled at an instant.
 *
 * Each code's changes run forward in time and alternate between the principal and
 * the agent. The one exception is a replacement: a change not yet in effect may be
 * replaced at its own instant by the opposite change, when the caller says when it
 * decides it. At any instant exactly one change is in force, the latest effective
 * at or before it, and of two changes at one instant the one recorded later.
 * Before a code's first change, and for a code that has never changed, the agent
 * settles it.
 *
 * The principal-terms aggregate calls this before recording; you rarely need it
 * on its own.
 */
final class PrincipalTermsPolicy
{
    /**
     * Who settled a code at an instant. A change takes effect from its own instant,
     * inclusive, and the latest change in force answers.
     *
     * Two changes share an instant only when one replaced the other before it took
     * effect ({@see decide()}); the one recorded later answers. Apart from that tie,
     * the answer does not depend on the order the changes are listed in.
     *
     * @param list<TaxSettlementChange> $changes
     */
    public static function settlementAt(array $changes, string $code, Instant $at): TaxSettlement
    {
        $inForce = null;

        foreach ($changes as $change) {
            if ($change->code !== $code || $change->effectiveFrom->isAfter($at)) {
                continue;
            }

            if ($inForce !== null && $change->effectiveFrom->isBefore($inForce->effectiveFrom)) {
                continue;
            }

            $inForce = $change;
        }

        return $inForce->settlement ?? TaxSettlement::Agent;
    }

    /**
     * Whether a change is new and should be recorded. The same change delivered
     * again is not, and answers false so nothing is recorded twice.
     *
     * Pass `$asOf`, the instant you decide the change at, to have it judged against
     * your clock:
     *
     * - a change dated before `$asOf` is refused as backdated, since placements
     *   already booked keep their routing and would not follow it;
     * - a change at the same instant as the code's latest change replaces that
     *   change, provided it has not taken effect: `$asOf` must be strictly before
     *   its instant, since a change is in force from its own instant.
     *
     * Without `$asOf` neither applies: a change may be dated in the past, and a
     * change at the latest change's instant is refused.
     *
     * A change identical to a recorded one is a redelivery only while that recorded
     * change still stands at its instant. Once a later change has replaced it there,
     * the identical change would reinstate it, which is refused: record it from
     * another instant.
     *
     * @param list<TaxSettlementChange> $changes the changes already recorded, in the order they were recorded
     *
     * @throws DomainException when the change would reinstate a replaced change, is backdated against `$asOf`,
     *     is before the code's latest change or at its instant once that has taken effect or with no `$asOf`,
     *     or would leave the code settled as it already is (programmer error)
     */
    public static function decide(array $changes, TaxSettlementChange $change, ?Instant $asOf = null): bool
    {
        $latest = null;
        $identical = null;
        $replaced = false;

        foreach ($changes as $recorded) {
            if ($recorded->code !== $change->code) {
                continue;
            }

            // A change recorded after the identical one, at the same instant, replaced it.
            if ($identical !== null && $recorded->effectiveFrom->isEqualTo($identical->effectiveFrom)) {
                $replaced = true;
            }

            if ($recorded->equals($change)) {
                $identical = $recorded;
            }

            $latest = $recorded;
        }

        // An identical change that still stands is the same fact delivered again;
        // one that was replaced at its instant can only be a reinstatement.
        if ($identical !== null) {
            if ($replaced) {
                throw new DomainException(
                    "Tax code {$change->code} was settled by the {$change->settlement->value} from "
                    . "{$change->effectiveFrom} until that change was replaced at the same instant; it cannot be "
                    . 'reinstated there. Record it from another instant.',
                );
            }

            return false;
        }

        if ($asOf !== null && $change->effectiveFrom->isBefore($asOf)) {
            throw new DomainException(
                "A change to tax code {$change->code} from {$change->effectiveFrom} decided at {$asOf} would be "
                . 'backdated; record terms changes before they take effect.',
            );
        }

        if ($latest !== null && $asOf !== null && $change->effectiveFrom->isEqualTo($latest->effectiveFrom)) {
            // An identical change has been dealt with above, so this one is the
            // opposite settlement at the same instant: a replacement.
            if (!$asOf->isBefore($latest->effectiveFrom)) {
                throw new DomainException(
                    "Tax code {$change->code} last changed from {$latest->effectiveFrom}, which took effect by "
                    . "{$asOf}; it can no longer be replaced.",
                );
            }

            return true;
        }

        if ($latest !== null && !$change->effectiveFrom->isAfter($latest->effectiveFrom)) {
            throw new DomainException(
                "Tax code {$change->code} last changed from {$latest->effectiveFrom}; a change from "
                . "{$change->effectiveFrom} must come after it.",
            );
        }

        if (($latest->settlement ?? TaxSettlement::Agent) === $change->settlement) {
            throw new DomainException(
                "Tax code {$change->code} is already settled by the {$change->settlement->value} from "
                . "{$change->effectiveFrom}.",
            );
        }

        return true;
    }
}
