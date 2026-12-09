<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use Psl\Iter;

/**
 * The state machine for a Payment attempt, one transition table per method family.
 *
 * {@see self::canTransition()} answers whether a command may move the payment from
 * one state to another. The other predicates cover the checks that move no state, or
 * move it outside the table: requesting a capture, drawing on a live hold, resolving
 * a dispute. A lender that pays for a financed order is recorded as a lender advance,
 * never as a Payment attempt.
 */
final class PaymentLifecycle
{
    public static function canTransition(MethodFamily $family, PaymentState $from, PaymentState $to): bool
    {
        return Iter\contains(self::allowedFrom($family, $from), $to);
    }

    /**
     * A capture may be requested only against an already-authorized payment, or
     * against one already partially captured (further slices). This records the
     * capture instruction and does not itself move state, so it sits outside the
     * {@see self::canTransition()} table.
     */
    public static function canRequestCapture(PaymentState $from): bool
    {
        return $from === PaymentState::Authorized || $from === PaymentState::Captured;
    }

    /**
     * Whether there is still a hold to draw on, increment or give back.
     *
     * One predicate for three commands, because they all need the same thing: a live hold. It
     * is `Authorized` always, and `Captured` only when the programme's terms say the residual
     * survived the first draw — which is the whole of the difference between the two card
     * programmes. Every other state has no hold: voided and expired released it, failed never
     * placed one, and a disputed or lost attempt is past the point of drawing on anything.
     *
     * Outside the {@see self::canTransition()} table because none of the three moves state: a
     * capture's own transition is the table's business, while an increment and a reversal only
     * change the ceiling.
     */
    public static function holdIsDrawable(PaymentState $state, bool $holdSurvivesPartialCapture): bool
    {
        return $state === PaymentState::Authorized || $state === PaymentState::Captured && $holdSurvivesPartialCapture;
    }

    /**
     * Whether the attempt has ended without recourse: declined, its hold released or expired
     * before ever being drawn, or a dispute lost. From these four nothing more can happen to
     * the attempt (no capture, no chained transaction), apart from the scheme's dispute fee
     * on a lost dispute ({@see PaymentPolicy::assertDisputeFeeCanBeCharged()}).
     *
     * Distinct from every other state, including the settled ones and even
     * {@see PaymentState::Disputed} itself: a live or won dispute leaves the underlying
     * transaction's history intact, so a fact that only describes what already happened to it
     * (a network reference it was issued, a mandate it was agreed under) still has something to
     * attach to. These four leave nothing left to describe.
     */
    public static function hasEnded(PaymentState $state): bool
    {
        return match ($state) {
            PaymentState::Failed,
            PaymentState::Voided,
            PaymentState::AuthorizationExpired,
            PaymentState::DisputeLost,
                => true,
            default => false,
        };
    }

    /**
     * A dispute can only be resolved from the Disputed state. Resolution moves state
     * explicitly in the aggregate rather than through a transition edge, so this too
     * sits outside the {@see self::canTransition()} table.
     *
     * `DisputeLost` is excluded on purpose: a loss is the end of the attempt, so a second
     * resolution of it — an amended scheme decision, a redelivery under a new event id — must
     * be refused rather than quietly moving a terminal attempt back into a settled state.
     */
    public static function canResolveDispute(PaymentState $from): bool
    {
        return $from === PaymentState::Disputed;
    }

    /**
     * Where a resolved dispute leaves the attempt.
     *
     * A win hands back the settled state the dispute was raised from — `Captured` for a
     * card, `Confirmed` for a direct debit — which is why the origin is an argument
     * rather than a constant: the two families settle into different states and a
     * resolution that assumed one would corrupt the other.
     *
     * A loss ends the attempt at {@see PaymentState::DisputeLost} whatever it settled
     * into, because the money is gone and there is nothing to go back to.
     *
     * The resolution is whole, never partial. `dispute()` bounds each claim against the
     * settled total one claim at a time — see {@see PaymentAmountPolicy::assertDisputeWithinSettled()}
     * — but a resolution carries no amount and this returns no amount either: a scheme rules on
     * a *case*, and a case has one terminal outcome. What varies between claims is which
     * case, not how much of one — so a partially-resolved dispute is not a state the
     * schemes produce, and modelling it would invent an amount no gateway ever sends.
     * The lifecycle enforces the same thing structurally by refusing a second dispute
     * while one is open ({@see self::canTransition()} leaves `Disputed` with no edges), so
     * there is only ever one open case for a resolution to be about.
     *
     * A win exposes the settled amount again in full, because the money really did come
     * back: an issuer may escalate to pre-arbitration and reclaim all of it. That is why
     * the claim bound weighs one claim rather than accumulating — see
     * {@see PaymentAmountPolicy::assertDisputeWithinSettled()}.
     *
     * A loss forecloses the rest of the settled amount as a side effect of being terminal:
     * a £60 claim lost against a £100 charge leaves the remaining £40 unclaimable, because
     * nothing at all can happen to the attempt afterwards. That is the intended reading of
     * "terminal" and it errs against the payer, but a second claim under a different reason
     * code is rare enough that admitting one would cost more in reachable state than it
     * bought.
     */
    public static function stateAfterResolution(DisputeOutcome $outcome, PaymentState $disputedFrom): PaymentState
    {
        return match ($outcome) {
            DisputeOutcome::Won => $disputedFrom,
            DisputeOutcome::Lost => PaymentState::DisputeLost,
        };
    }

    /**
     * @return list<PaymentState>
     */
    private static function allowedFrom(MethodFamily $family, PaymentState $from): array
    {
        return match ($family) {
            MethodFamily::Instant, MethodFamily::Recurring => self::immediate($from),
            MethodFamily::AuthCapture => self::authCapture($from),
            MethodFamily::Mandate => self::mandate($from),
        };
    }

    /**
     * @return list<PaymentState>
     */
    private static function immediate(PaymentState $from): array
    {
        return match ($from) {
            PaymentState::Initiated => [PaymentState::RequiresAction, PaymentState::Captured, PaymentState::Failed],
            PaymentState::RequiresAction => [PaymentState::Captured, PaymentState::Failed],
            PaymentState::Captured => [PaymentState::Disputed],
            PaymentState::Authorized,
            PaymentState::Submitted,
            PaymentState::Confirmed,
            PaymentState::Disputed,
            PaymentState::DisputeLost,
            PaymentState::Failed,
            PaymentState::Voided,
            PaymentState::AuthorizationExpired,
                => [],
        };
    }

    /**
     * @return list<PaymentState>
     */
    private static function authCapture(PaymentState $from): array
    {
        return match ($from) {
            PaymentState::Initiated => [PaymentState::RequiresAction, PaymentState::Authorized, PaymentState::Failed],
            PaymentState::RequiresAction => [PaymentState::Authorized, PaymentState::Failed],
            PaymentState::Authorized => [
                PaymentState::Captured,
                PaymentState::Voided,
                PaymentState::AuthorizationExpired,
            ],
            PaymentState::Captured => [PaymentState::Captured, PaymentState::Disputed],
            PaymentState::Submitted,
            PaymentState::Confirmed,
            PaymentState::Disputed,
            PaymentState::DisputeLost,
            PaymentState::Failed,
            PaymentState::Voided,
            PaymentState::AuthorizationExpired,
                => [],
        };
    }

    /**
     * @return list<PaymentState>
     */
    private static function mandate(PaymentState $from): array
    {
        return match ($from) {
            PaymentState::Initiated => [PaymentState::RequiresAction, PaymentState::Submitted, PaymentState::Failed],
            PaymentState::RequiresAction => [PaymentState::Submitted, PaymentState::Failed],
            PaymentState::Submitted => [PaymentState::Confirmed, PaymentState::Failed],
            PaymentState::Confirmed => [PaymentState::Disputed],
            PaymentState::Authorized,
            PaymentState::Captured,
            PaymentState::Disputed,
            PaymentState::DisputeLost,
            PaymentState::Failed,
            PaymentState::Voided,
            PaymentState::AuthorizationExpired,
                => [],
        };
    }
}
