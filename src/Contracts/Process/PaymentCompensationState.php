<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Psl\Iter;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a chargeback saga remembers about one dispute episode: the payment being
 * disputed, the order it funded, how much the scheme is reclaiming, how much of that could
 * actually be reversed, whether the Allocation stream has confirmed it, and — if the dispute
 * was later resolved — the re-allocation putting the money back.
 *
 * No `TenantId` appears: the tenant lives in the {@see ProcessStateKey}.
 *
 * ## Why an episode ends by returning to the start
 *
 * Resolving a dispute in the merchant's favour restores the payment to the settled state it
 * was disputed from (`Captured` or `Confirmed`), and the Payment lifecycle permits those
 * states to be disputed again. So a resolution is not the end of the saga's life — it is the
 * end of one episode, after which {@see self::restored()} clears the episode and leaves the
 * payment watched exactly as before. A saga that closed here would silently ignore every later
 * dispute on the same payment.
 *
 * A lost dispute ends the episode too, and it ends it with nothing to put back: the scheme
 * kept the money, so the reversal simply stands. The saga still does not complete, because the
 * lifetime-wide {@see $handled} record is the only thing standing between a delayed redelivery
 * of this episode's own dispute and a phantom episode opened by a fresh instance.
 *
 * ## Why one movement slot serves two movements
 *
 * A reversal and the re-allocation that undoes it never overlap — the money must come out
 * before it can go back — so {@see $movement} holds whichever is currently awaiting an
 * accounting, and {@see $phase} says which it is. That pairing is also what keeps the two
 * apart under redelivery: a reversal fact is only ever folded in `Reversing` and an
 * allocation fact only in `Restoring`, so a stale fact of either kind can never be counted
 * against the other movement even when the amounts are identical.
 *
 * ## Only a causation-matched fact is folded
 *
 * Neither movement can be recognised from what its facts say. A reversal of this payment is identical
 * whether a chargeback or a refund asked for it — same stream, same source, same obligation, and the
 * same amount whenever the two agree — and a re-allocation is identical to the original capture, since
 * it puts back exactly what the reversal took out.
 *
 * So both are gated on causation: the saga names an identity when it issues the command
 * ({@see AddressedCommand::causedBy()}) and holds it in {@see $causation}, and a returning fact that
 * does not carry it back is remembered for deduplication ({@see self::handled()}) but folds nothing.
 * Because a matched fact is provably this saga's, a partially applied movement completes correctly:
 * the applied part and the spill are both attributable, so together they explain the offer.
 *
 * **The framework adapter must carry `CAUSATION_ID` onto every message a command produces.** Without
 * it, a movement stalls with its command already issued. That is deliberately fail-closed: a visible
 * stall is recoverable, and compensating one physical movement twice is not.
 *
 * ## Why the amounts are remembered separately
 *
 * {@see $disputed} is what the scheme said it was taking; {@see $commanded} is what the
 * allocation could actually give back. They differ whenever a payment funded less of the
 * obligation than is now being reclaimed — a stale bound, or a payment already partly
 * refunded. Keeping both is what lets the outbound notification state the shortfall instead
 * of quietly presenting the smaller number as the whole story.
 */
final readonly class PaymentCompensationState
{
    /**
     * @param Option<PaymentId> $payment `None` until `billing.payment.initiated` has been seen
     * @param Option<OrderId> $order the order this payment funded
     * @param Option<Money> $disputed what the scheme is reclaiming
     * @param Option<Money> $commanded what was actually reversible and reversed
     * @param Option<Instant> $disputedAt when the scheme said it happened
     * @param Option<DeadlineId> $deadline the evidence deadline currently armed, if any
     * @param Option<AllocationId> $allocation the stream commanded, and the only stream whose facts
     *                                        may account for this episode
     * @param Option<PendingMovement> $movement whichever movement is awaiting an accounting
     * @param Option<non-empty-string> $resolution the scheme's identity for the resolution once it has
     *                                            come — kept so the money can be put back, and so a
     *                                            redelivered resolution changes nothing
     * @param Option<DisputeOutcome> $outcome which way the scheme decided, once it has — the two endings
     *                                       are opposites, so the episode cannot be concluded without it
     * @param list<EventId> $handled every message this process has already acted on or recognised as
     *                               its own, for the whole of its life — see {@see self::handled()}
     * @param Option<non-empty-string> $causation the identity the OUTSTANDING movement's own facts must carry
     *                                            back before they may be counted — see {@see self::isCausedBy()}
     */
    public function __construct(
        public PaymentCompensationPhase $phase,
        public Option $payment,
        public Option $order,
        public Option $disputed,
        public Option $commanded,
        public Option $disputedAt,
        public Option $deadline,
        public Option $allocation,
        public Option $movement,
        public Option $resolution,
        public array $handled = [],
        public Option $causation = new None(),
        public Option $outcome = new None(),
    ) {}

    public static function fresh(): self
    {
        return new self(
            PaymentCompensationPhase::Watching,
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
        );
    }

    /** The payment and the order it funds are known; nothing is disputed yet. */
    public function watching(PaymentId $payment, OrderId $order): self
    {
        return new self(
            PaymentCompensationPhase::Watching,
            Some($payment),
            Some($order),
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            $this->deadline,
            $this->allocation,
            $this->movement,
            $this->resolution,
            $this->handled,
            $this->causation,
            $this->outcome,
        );
    }

    /**
     * A reversal has been commanded for {@see $commanded} of the {@see $disputed} the scheme
     * reclaimed, and this stream owes an accounting for it.
     *
     * @param non-empty-string $causation the identity the reversal's own facts must carry back
     */
    public function reversing(
        Money $disputed,
        Money $commanded,
        Instant $disputedAt,
        AllocationId $allocation,
        PendingMovement $movement,
        string $causation,
    ): self {
        return new self(
            PaymentCompensationPhase::Reversing,
            $this->payment,
            $this->order,
            Some($disputed),
            Some($commanded),
            Some($disputedAt),
            $this->deadline,
            Some($allocation),
            Some($movement),
            $this->resolution,
            $this->handled,
            Some($causation),
            $this->outcome,
        );
    }

    /**
     * There was nothing this payment could give back — it allocated nothing anywhere, so a
     * reversal would be rejected by every stream. The dispute is still recorded, because an
     * operator has to see that money left with no allocation to answer for it.
     */
    public function nothingToReverse(Money $disputed, Instant $disputedAt): self
    {
        return new self(
            PaymentCompensationPhase::Reversed,
            $this->payment,
            $this->order,
            Some($disputed),
            Some(Money::zero($disputed->getCurrency())),
            Some($disputedAt),
            $this->deadline,
            $this->allocation,
            None(),
            $this->resolution,
            $this->handled,
            None(),
            $this->outcome,
        );
    }

    /** Hold this evidence deadline. */
    public function awaitingDeadline(DeadlineId $deadline): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            Some($deadline),
            $this->allocation,
            $this->movement,
            $this->resolution,
            $this->handled,
            $this->causation,
            $this->outcome,
        );
    }

    /**
     * The evidence deadline is no longer held — it fired, or the dispute was resolved before
     * it could. Released rather than remembered: it cannot fire twice.
     */
    public function deadlinePassed(): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            None(),
            $this->allocation,
            $this->movement,
            $this->resolution,
            $this->handled,
            $this->causation,
            $this->outcome,
        );
    }

    /**
     * The scheme decided, under this identity — and which way.
     *
     * The outcome is remembered rather than acted on immediately because the two facts race:
     * a decision can arrive while the reversal that took the money out is still unaccounted
     * for, and neither ending can be concluded until it has landed. See
     * {@see self::wasLost()}.
     *
     * @param non-empty-string $gatewayEventId the scheme's own identity for the resolution
     */
    public function resolved(DisputeOutcome $outcome, string $gatewayEventId): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            $this->deadline,
            $this->allocation,
            $this->movement,
            Some($gatewayEventId),
            $this->handled,
            $this->causation,
            Some($outcome),
        );
    }

    /**
     * The money is going back: a re-allocation is out and this stream owes an accounting.
     *
     * @param non-empty-string $causation the identity the re-allocation's facts must carry back
     */
    public function restoring(PendingMovement $movement, string $causation): self
    {
        return new self(
            PaymentCompensationPhase::Restoring,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            $this->deadline,
            $this->allocation,
            Some($movement),
            $this->resolution,
            $this->handled,
            Some($causation),
            $this->outcome,
        );
    }

    /**
     * The episode is over. Everything about it is cleared and the payment is watched again,
     * because it can be disputed afresh — keeping the old amounts would let a second
     * episode's notification report the first one's figures.
     */
    public function restored(): self
    {
        return new self(
            PaymentCompensationPhase::Watching,
            $this->payment,
            $this->order,
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            // Everything about the episode goes — except what this process has SEEN. That record is
            // the only thing standing between a delayed redelivery from episode 1 and an equal-amount
            // episode 2 it would otherwise fit perfectly: same payment, same order, same obligation,
            // same amounts. Clearing it along with the rest would reopen every hole the episode's own
            // guards close, because those guards all key on the episode, never on the message.
            $this->handled,
            // The causation does NOT survive: it names the movement this episode commanded, and that
            // movement has just been cleared. Carrying it into the next episode leaves an identity
            // pointing at nothing, matched only by luck of the phase test short-circuiting first.
            None(),
            // Nor does the outcome: it belongs to the episode that has just ended. Carrying a
            // `Lost` into the next episode would conclude it the moment its reversal landed,
            // before the scheme had said anything at all.
            None(),
        );
    }

    /**
     * Fold one Allocation fact into whichever movement is outstanding.
     *
     * The phase advances only out of {@see PaymentCompensationPhase::Reversing}: a reversal
     * fully accounted for becomes {@see PaymentCompensationPhase::Reversed}. A restoration
     * that completes is left in place for the caller to announce **before**
     * {@see self::restored()} clears the episode, because the announcement needs the figures
     * that clearing throws away.
     *
     * @param callable(PendingMovement): PendingMovement $accounting
     */
    public function account(callable $accounting): self
    {
        $movement = $this->movement->unwrapOr(null);

        if ($movement === null) {
            return $this;
        }

        $accounted = $accounting($movement);
        $advances = $this->phase === PaymentCompensationPhase::Reversing && $accounted->isAccounted();

        return new self(
            $advances ? PaymentCompensationPhase::Reversed : $this->phase,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            $this->deadline,
            $this->allocation,
            Some($accounted),
            $this->resolution,
            $this->handled,
            $this->causation,
            $this->outcome,
        );
    }

    /**
     * Remember one message for the **whole life** of this process, not just this episode.
     *
     * Every other guard here is episode-scoped — `isWatching()` refuses a second dispute,
     * `hasResolution()` refuses a second resolution, a movement refuses a fact it has already
     * counted — and all of them are wiped by {@see self::restored()}, because that is what makes the
     * saga reusable. That reuse is precisely what a delayed redelivery exploits: episode 1's dispute
     * can open episode 3, its resolution can resolve episode 2 early, and its reversal or restoration
     * can acknowledge episode 2's identically-shaped movement. Nothing in the *payload* distinguishes
     * them, so only the envelope's identity can.
     *
     * Idempotent, so a caller may record a message it has recognised without first checking.
     */
    public function handled(EventId $event): self
    {
        if ($this->hasHandled($event)) {
            return $this;
        }

        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->disputed,
            $this->commanded,
            $this->disputedAt,
            $this->deadline,
            $this->allocation,
            $this->movement,
            $this->resolution,
            [...$this->handled, $event],
            $this->causation,
            $this->outcome,
        );
    }

    /** True when this message has already been acted on, in this episode or any earlier one. */
    public function hasHandled(EventId $event): bool
    {
        return Iter\any($this->handled, static fn(EventId $seen): bool => $seen->equals($event));
    }

    /** True once `billing.payment.initiated` has been folded in; nothing acts before that. */
    public function isStarted(): bool
    {
        return $this->payment->isSome() && $this->order->isSome();
    }

    /** True while no dispute is open — the only phase in which one may be opened. */
    public function isWatching(): bool
    {
        return $this->phase === PaymentCompensationPhase::Watching;
    }

    /**
     * True while a commanded reversal is still outstanding — the only phase in which a
     * reversal fact may account for anything.
     *
     * Once the movement is fully accounted the phase leaves `Reversing`, and that is what
     * makes a redelivered `billing.allocation.reversed` a no-op: folding it again would be harmless
     * to the arithmetic (the event id is already recorded) but would re-announce the
     * chargeback, telling a consumer to tear a service down twice.
     */
    public function isReversing(): bool
    {
        return $this->phase === PaymentCompensationPhase::Reversing;
    }

    /** True once the commanded reversal has been fully accounted for by its stream. */
    public function isReversed(): bool
    {
        return $this->phase === PaymentCompensationPhase::Reversed;
    }

    /**
     * True while a re-allocation is outstanding — the only phase in which an allocation fact
     * may account for anything, which is what keeps it from being mistaken for a reversal.
     */
    public function isRestoring(): bool
    {
        return $this->phase === PaymentCompensationPhase::Restoring;
    }

    /** True once the re-allocation has been fully explained and the episode may be closed. */
    public function isRestored(): bool
    {
        return $this->isRestoring() && $this->isAccounted();
    }

    /**
     * True when a message carries back the causation of the movement this saga is currently waiting on.
     *
     * The only thing that can prove a returning Allocation fact was caused by *this* saga's own command.
     * Both directions need it, for the same reason: what the fact says is reproducible by someone else.
     *
     * - A reversal of this payment is identical whether a chargeback or a refund asked for it —
     *   same stream, same source, same obligation, and the same amount whenever the two agree. One
     *   physical movement would then acknowledge both sagas, and be announced twice.
     * - A re-allocation is identical to the original capture, since it puts back exactly what the
     *   reversal took out; and accumulating spills means any unrelated overpayments summing to the
     *   offer would serve just as well.
     *
     * One slot serves both because the two never overlap: the money must come out before it can go
     * back. See {@see AddressedCommand::causedBy()}.
     */
    public function isCausedBy(?string $causation): bool
    {
        return $causation !== null
        && $this->causation->isSomeAnd(static fn(string $held): bool => $held === $causation);
    }

    /** True when the scheme has decided, whichever way. */
    public function hasResolution(): bool
    {
        return $this->resolution->isSome();
    }

    /**
     * True when the scheme decided against the merchant.
     *
     * The one branch that separates the two endings: a win owes the obligation a
     * re-allocation, a loss owes it nothing — the money is where the scheme put it. Read
     * only once {@see self::hasResolution()} holds, so an unresolved episode is never
     * mistaken for a lost one.
     */
    public function wasLost(): bool
    {
        return $this->outcome->isSomeAnd(static fn(DisputeOutcome $outcome): bool => $outcome === DisputeOutcome::Lost);
    }

    /**
     * What the Allocation stream actually took back — the amount to put back when a dispute is
     * resolved. Never what was *commanded*: only the acknowledged figure is money that
     * genuinely left the obligation.
     */
    public function reversedAmount(Money $zero): Money
    {
        return $this->movement->mapOrElse(
            static fn(): Money => $zero,
            static fn(PendingMovement $movement): Money => $movement->recorded,
        );
    }

    /**
     * The orders whose Allocation streams accounted for the movement in hand — never merely
     * the order the payment was for. Downstream action on a chargeback is hard to undo, so a
     * consumer is told about an order only once its movement has really landed.
     *
     * @return list<OrderId>
     */
    public function reversedOrders(): array
    {
        if ($this->isWatching() || $this->isReversing()) {
            return [];
        }

        return $this->movement->mapOrElse(static fn(): array => [], static fn(PendingMovement $movement): array => [
            $movement->order,
        ]);
    }

    /**
     * Read only by {@see self::isRestored()}, and `restoring()` always records the movement it waits
     * on — so a movement is always there to be asked.
     */
    private function isAccounted(): bool
    {
        return $this->movement->isSomeAnd(static fn(PendingMovement $movement): bool => $movement->isAccounted());
    }
}
