<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Iter;

/**
 * One movement a saga asked an Allocation stream for, and what that stream has actually
 * accounted for so far.
 *
 * ## Why the amounts are tracked, not just the fact of a reply
 *
 * "The stream said something" is too weak to finish on. A distribution offer can be
 * capped: Allocation applies what fits and spills the remainder as a separate
 * overpayment fact. If the saga resolved on the first `billing.allocation.recorded` it saw, it
 * would call a distribution done while part of the advance was still unaccounted for —
 * and on an advance shared across orders that is precisely how a stale-high early bound leaves a
 * later order unfunded with nobody noticing.
 *
 * ## Why the accounting has to be idempotent, and exact
 *
 * Dispatch is at-least-once, so the same `billing.allocation.recorded` can arrive twice. Blind
 * accumulation would count 90 of a 120 offer as 180 — and with a `>=` completion test the
 * movement would settle on that duplicate, before the 30 spill arrived, resolving the
 * whole distribution early on money that never landed. Two rules prevent it:
 *
 * - every fact is folded in at most once, by {@see EventId} — the envelope identity,
 *   not the payload, because two genuine facts can carry equal amounts;
 * - a movement is accounted for on exact equality with what was expected, never on
 *   `>=`, so over-counting cannot look like completion.
 *
 * A recorded fact must also name the obligation this movement was commanded against; one
 * recorded elsewhere says nothing about this offer.
 *
 * For a compensation the match is stricter still: a reversal is commanded for an exact
 * amount against an exact obligation, so a delayed or duplicated `billing.allocation.reversed`
 * from the same source and stream must be matched on its full payload
 * ({@see self::matchesExactly()}) before it may account for anything.
 */
final readonly class PendingMovement
{
    /**
     * @param list<EventId> $accountedBy the facts already folded in, so redelivery cannot double-count
     */
    private function __construct(
        public OrderId $order,
        public ObligationRef $obligation,
        public Money $expected,
        public Money $recorded,
        public Money $excess,
        public array $accountedBy,
    ) {}

    public static function of(OrderId $order, ObligationRef $obligation, Money $expected): self
    {
        $zero = Money::zero($expected->getCurrency());

        return new self($order, $obligation, $expected, $zero, $zero, []);
    }

    /**
     * Raise what this movement is waiting to have explained, because more money was
     * offered to the same obligation on the same stream.
     *
     * A partially-captured authorization is captured again; both captures allocate to
     * the one order obligation, from the one funding source, on the one Allocation
     * stream. The resulting `billing.allocation.recorded` facts are therefore mutually
     * indistinguishable — same source, same obligation, and (because Allocation caps
     * what it is offered) amounts that need not match either offer. Tracking a separate
     * movement per capture would leave the saga guessing which fact belonged to which,
     * so the offers are accumulated into one expectation instead and the stream's facts
     * are accounted against the total.
     *
     * What has already been explained is deliberately preserved: raising the
     * expectation must not un-count a fact that has landed, and must not clear the
     * {@see $accountedBy} record that keeps a redelivery from counting twice. Whether
     * a *particular* offer has already been added is the caller's question, not this
     * value object's — the saga keys that on the gateway's own event id.
     */
    public function expecting(Money $additional): self
    {
        return new self(
            $this->order,
            $this->obligation,
            $this->expected->plus($additional),
            $this->recorded,
            $this->excess,
            $this->accountedBy,
        );
    }

    /**
     * Allocation applied this much to the obligation.
     *
     * A no-op when the fact has already been folded in, or when it names a different
     * obligation — either way it says nothing new about this offer.
     */
    public function record(EventId $event, ObligationRef $obligation, Money $amount): self
    {
        if ($this->hasAccountedFor($event) || !$this->obligation->equals($obligation)) {
            return $this;
        }

        return new self(
            $this->order,
            $this->obligation,
            $this->expected,
            $this->recorded->plus($amount),
            $this->excess,
            [...$this->accountedBy, $event],
        );
    }

    /**
     * Allocation could not absorb this much and spilled it as overpayment. Carries no
     * obligation of its own — `billing.allocation.overpayment_detected` names only the source — so
     * the stream it was recorded on is what ties it to this movement.
     */
    public function spill(EventId $event, Money $excess): self
    {
        if ($this->hasAccountedFor($event)) {
            return $this;
        }

        return new self(
            $this->order,
            $this->obligation,
            $this->expected,
            $this->recorded,
            $this->excess->plus($excess),
            [...$this->accountedBy, $event],
        );
    }

    /** True when this fact has already been counted. */
    public function hasAccountedFor(EventId $event): bool
    {
        return Iter\any($this->accountedBy, static fn(EventId $seen): bool => $seen->equals($event));
    }

    /** Everything the stream has told us about this offer. */
    public function accounted(): Money
    {
        return $this->recorded->plus($this->excess);
    }

    /**
     * True once the offer is exactly explained — applied, spilled, or a mix summing to
     * what was asked. Deliberately not `>=`: an over-count is a symptom of double-counting,
     * and treating it as completion would let a duplicate resolve a distribution early.
     */
    public function isAccounted(): bool
    {
        return $this->accounted()->isEqualTo($this->expected);
    }

    /**
     * True when a reversal fact is exactly the one this movement commanded: same
     * obligation, same amount.
     */
    public function matchesExactly(ObligationRef $obligation, Money $amount): bool
    {
        return $this->obligation->equals($obligation) && $amount->isEqualTo($this->expected);
    }
}
