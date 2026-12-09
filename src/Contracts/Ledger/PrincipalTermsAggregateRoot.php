<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use DomainException;
use EventSauce\EventSourcing\AggregateRoot;
use InvalidArgumentException;

/**
 * The terms an agent holds with one principal that decide how its agency
 * placements are booked, one stream per principal
 * ({@see PrincipalTermsId::forPrincipal()}).
 *
 * Today the terms record one thing: which tax codes the principal settles with the
 * authority itself. Each election and revocation takes effect from an instant, so
 * a change to the terms is recorded ahead of time and applies from the
 * day it says. A stream nobody has written to is a principal with no elections:
 * every code is settled by the agent, and placements book tax to
 * `tax_liability:{code}` exactly as they would without terms at all.
 *
 * Ask {@see taxSettlementAt()} when you book a placement, or let
 * `AgencyComponents::settledUnder()` ask it for every code, and book the
 * answer with the placement. The placement keeps the routing it booked, so a later
 * change to the terms never moves money already placed.
 *
 * Each code's changes run forward in time and alternate: an election, then a
 * revocation, then an election. A change not yet in effect may be replaced at its
 * own instant by the opposite change, but only when the caller passes the instant
 * it decides that at (`$asOf`); of two changes at one instant, the one recorded
 * later answers. That is what gives "how was this code settled at this instant?"
 * exactly one answer.
 *
 * @extends AggregateRoot<PrincipalTermsId>
 */
interface PrincipalTermsAggregateRoot extends AggregateRoot
{
    /**
     * Record that the principal settles a tax code itself from an instant on.
     *
     * Delivering the same election again records nothing. At the instant of a
     * revocation that has not taken effect, an election replaces it, withdrawing
     * the revocation; see {@see revokeTaxPassThrough()} for how a replacement is
     * judged.
     *
     * Pass `$asOf`, the instant you decide the change at, from your clock. A change
     * dated before it is then refused as backdated: placements already booked keep
     * the routing they were booked with and would not follow it. Without `$asOf`
     * the change may be dated in the past, and placements already booked still keep
     * their routing.
     *
     * `$effectiveFrom` is an instant, so a start date in local time must be
     * converted first: 1 January begins at `2027-01-01T00:00Z` in UTC, but in a
     * timezone ahead of UTC it begins the evening before.
     *
     * @throws DomainException when the election would reinstate a withdrawn one, is backdated against `$asOf`,
     *     is before the code's latest change or at its instant once that has taken effect or with no `$asOf`, or
     *     the code is already settled by the principal from then (programmer error)
     * @throws InvalidArgumentException when the code is empty (programmer error)
     */
    public function electTaxPassThrough(string $code, Instant $effectiveFrom, ?Instant $asOf = null): void;

    /**
     * Record that the agent settles a tax code again from an instant on, ending an
     * election.
     *
     * Delivering the same revocation again records nothing.
     *
     * To withdraw an election scheduled for the future, revoke it at its own instant
     * and pass `$asOf`. The revocation then replaces the election, so the principal
     * never settles the code from it. It is accepted only while `$asOf` is strictly
     * before the election's instant, since a change is in force from its own
     * instant. Without `$asOf`, or once the election has taken effect, a revocation
     * at its instant is refused; ending it from a later instant leaves the election
     * in force until then.
     *
     * A withdrawn election cannot be reinstated at the same instant: electing there
     * again is refused rather than read as a redelivery, because the election it
     * repeats no longer stands. Elect from another instant.
     *
     * Pass `$asOf`, the instant you decide the change at, from your clock. A change
     * dated before it is then refused as backdated: placements already booked keep
     * the routing they were booked with and would not follow it. Without `$asOf`
     * the change may be dated in the past, and placements already booked still keep
     * their routing.
     *
     * `$effectiveFrom` is an instant, so a start date in local time must be
     * converted first: 1 January begins at `2027-01-01T00:00Z` in UTC, but in a
     * timezone ahead of UTC it begins the evening before.
     *
     * @throws DomainException when the revocation would reinstate a withdrawn one, is backdated against
     *     `$asOf`, is before the code's latest change or at its instant once that has taken effect or with no
     *     `$asOf`, or the code is not settled by the principal from then (programmer error)
     * @throws InvalidArgumentException when the code is empty (programmer error)
     */
    public function revokeTaxPassThrough(string $code, Instant $effectiveFrom, ?Instant $asOf = null): void;

    /**
     * Who settled a tax code at an instant: the latest change effective at or
     * before it, or the agent when there is none. When a replacement left two
     * changes at one instant, the one recorded later answers.
     */
    public function taxSettlementAt(string $code, Instant $at): TaxSettlement;
}
