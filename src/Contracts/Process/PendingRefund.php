<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * One refund a coordination saga is following: what was asked for, the gateway window it
 * is under, and — once the gateway has paid out — the reversal that has to land against
 * the allocation the original charge made.
 *
 * There is one of these per {@see RefundId} because a charge can be refunded more than
 * once: `ChargeRefundability` permits cumulative refunds up to the captured amount, so
 * partial refunds are ordinary and may well overlap. Each carries its own window, its own
 * reversal and its own outcome, which is what stops one refund's failure standing down
 * another's timeout.
 */
final readonly class PendingRefund
{
    /**
     * @param Money $requested what the refund was asked for
     * @param Option<DeadlineId> $deadline the gateway window currently armed, if any
     * @param Option<AllocationId> $allocation the stream commanded, and the only stream whose facts
     *                                        may account for this refund
     * @param Option<PendingMovement> $movement the reversal awaiting acknowledgement
     * @param Option<Money> $reversed what was actually reversible and commanded
     * @param Option<Instant> $paidOutAt when the gateway said the money left
     * @param Option<non-empty-string> $causation the identity this refund's reversal facts must carry back —
     *                                           see {@see self::isCausedBy()}
     */
    public function __construct(
        public RefundId $refund,
        public RefundOutcome $outcome,
        public Money $requested,
        public Option $deadline,
        public Option $allocation,
        public Option $movement,
        public Option $reversed,
        public Option $paidOutAt,
        public Option $causation = new None(),
    ) {}

    public static function of(RefundId $refund, Money $requested): self
    {
        return new self($refund, RefundOutcome::Requested, $requested, None(), None(), None(), None(), None(), None());
    }

    /** Hold this gateway window. */
    public function awaitingDeadline(DeadlineId $deadline): self
    {
        return new self(
            $this->refund,
            $this->outcome,
            $this->requested,
            Some($deadline),
            $this->allocation,
            $this->movement,
            $this->reversed,
            $this->paidOutAt,
            $this->causation,
        );
    }

    /**
     * The window has fired, or has been stood down. Released rather than remembered: it
     * cannot fire twice, and a refund with no window is simply one nobody is timing.
     */
    public function withoutDeadline(): self
    {
        return new self(
            $this->refund,
            $this->outcome,
            $this->requested,
            None(),
            $this->allocation,
            $this->movement,
            $this->reversed,
            $this->paidOutAt,
            $this->causation,
        );
    }

    /**
     * The gateway paid out, but the prerequisite for acting on it is not here yet.
     *
     * A payout can only be turned into a reversal once the process knows which order the charge
     * funded, and that arrives on a different stream (`billing.payment.initiated`). Dispatch is
     * unordered, so the payout can easily come first. Recording it keeps the refund actionable
     * without depending on the payout being delivered a second time — at-least-once guarantees
     * *at least one* delivery, not another one after some unrelated prerequisite has changed.
     */
    public function paidOut(Instant $paidOutAt): self
    {
        return new self(
            $this->refund,
            $this->outcome,
            $this->requested,
            $this->deadline,
            $this->allocation,
            $this->movement,
            $this->reversed,
            Some($paidOutAt),
        );
    }

    /** True when the gateway has paid out but the reversal has yet to be commanded. */
    public function awaitsReversal(): bool
    {
        return $this->isPending() && $this->paidOutAt->isSome();
    }

    /**
     * The gateway paid out, and a reversal for {@see $reversed} is with this stream.
     *
     * @param non-empty-string $causation the identity the reversal's own facts must carry back
     */
    public function reversing(
        AllocationId $allocation,
        PendingMovement $movement,
        Money $reversed,
        Instant $paidOutAt,
        string $causation,
    ): self {
        return new self(
            $this->refund,
            RefundOutcome::Reversing,
            $this->requested,
            None(),
            Some($allocation),
            Some($movement),
            Some($reversed),
            Some($paidOutAt),
            Some($causation),
        );
    }

    /**
     * The gateway paid out, but the original charge had nothing left allocated for this
     * refund to reverse. Settled at once, because nothing is owed an acknowledgement.
     */
    public function nothingToReverse(Money $paidOut, Instant $paidOutAt): self
    {
        return new self(
            $this->refund,
            RefundOutcome::Settled,
            $this->requested,
            None(),
            $this->allocation,
            $this->movement,
            Some(Money::zero($paidOut->getCurrency())),
            Some($paidOutAt),
        );
    }

    /** The gateway refused it. No money moved, so there is nothing to compensate. */
    public function failed(): self
    {
        return new self(
            $this->refund,
            RefundOutcome::Failed,
            $this->requested,
            None(),
            $this->allocation,
            $this->movement,
            $this->reversed,
            $this->paidOutAt,
            $this->causation,
        );
    }

    /**
     * Fold one Allocation fact into this refund's reversal, settling it once the whole
     * commanded amount is accounted for.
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

        return new self(
            $this->refund,
            $accounted->isAccounted() ? RefundOutcome::Settled : $this->outcome,
            $this->requested,
            $this->deadline,
            $this->allocation,
            Some($accounted),
            $this->reversed,
            $this->paidOutAt,
            $this->causation,
        );
    }

    /**
     * True when a message carries back the causation of the reversal commanded for THIS refund.
     *
     * A refund's reversal and a chargeback's on the same charge are identical facts — same stream, same
     * funding source, same obligation, and the same amount whenever the two agree — so one physical
     * movement would otherwise acknowledge both and be compensated twice. It also tells two equal
     * refunds of the same charge apart: each reversal names its own.
     */
    public function isCausedBy(?string $causation): bool
    {
        return $causation !== null
        && $this->causation->isSomeAnd(static fn(string $held): bool => $held === $causation);
    }

    /** True while a commanded reversal is still outstanding. */
    public function isReversing(): bool
    {
        return $this->outcome === RefundOutcome::Reversing;
    }

    /** True before the gateway has said anything — the only state a window belongs in. */
    public function isPending(): bool
    {
        return $this->outcome === RefundOutcome::Requested;
    }
}
