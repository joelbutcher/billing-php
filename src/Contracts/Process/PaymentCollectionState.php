<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a payment-collection saga remembers about one payment: the order it funds, how
 * much can still be collected, the gateway instruction outstanding, and the allocation it
 * has commanded for what came in. Used by both the auth/capture and the direct-debit
 * collection sagas.
 *
 * Every capture on the payment is offered to the one Allocation stream behind its order,
 * so the captures accumulate into a single {@see PendingMovement}. The saga completes only
 * when nothing more can arrive and that movement is exactly accounted for; see
 * {@see PaymentCollectionPhase}.
 */
final readonly class PaymentCollectionState
{
    /**
     * @param Option<PaymentId> $payment `None` until `billing.payment.initiated` has been seen
     * @param Option<OrderId> $order the order this payment funds — `None` for a payment that funds none
     * @param Option<Money> $expected the most that can still be collected: the initiated amount,
     *                                narrowed to the authorized amount once a gateway authorizes less
     * @param Option<ExternalRef> $authorization the gateway's reference for the instruction now
     *                                            outstanding — the authorization to void under
     *                                            auth/capture, the scheme submission under direct
     *                                            debit. Set once the gateway has taken the
     *                                            instruction and never cleared, which is what makes
     *                                            it usable as a redelivery guard where the deadline
     *                                            is not: a deadline is released when it fires.
     * @param Option<DeadlineId> $deadline the timeout currently armed, if any
     * @param Option<AllocationId> $allocation the stream this saga commanded, and the only stream whose
     *                                        facts may account for it
     * @param Option<PendingMovement> $movement the accumulated offer awaiting an accounting
     * @param Option<Money> $collected everything collected so far, across every capture
     * @param list<non-empty-string> $collectedBy the gateway event ids already folded into the
     *                                            expectation, so a redelivery cannot offer twice
     */
    public function __construct(
        public PaymentCollectionPhase $phase,
        public Option $payment,
        public Option $order,
        public Option $expected,
        public Option $authorization,
        public Option $deadline,
        public Option $allocation,
        public Option $movement,
        public Option $collected,
        public array $collectedBy,
    ) {}

    public static function fresh(): self
    {
        return new self(
            PaymentCollectionPhase::Collecting,
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            [],
        );
    }

    /** The payment exists and funds a known order; nothing has come in yet. */
    public function initiated(PaymentId $payment, OrderId $order, Money $expected): self
    {
        return new self(
            PaymentCollectionPhase::Collecting,
            Some($payment),
            Some($order),
            Some($expected),
            None(),
            None(),
            None(),
            None(),
            None(),
            [],
        );
    }

    /**
     * A gateway authorized this much, under this reference.
     *
     * The expectation is narrowed to what was actually authorized: a gateway may
     * authorize less than was asked, and a saga still expecting the initiated amount
     * would never see the payment as fully collected and would never close.
     */
    public function authorized(Money $authorized, ExternalRef $authorization): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            Some($authorized),
            Some($authorization),
            $this->deadline,
            $this->allocation,
            $this->movement,
            $this->collected,
            $this->collectedBy,
        );
    }

    /**
     * The scheme has taken the collection. Records the reference without narrowing
     * {@see $expected} — unlike an authorization, a submission does not tell us the gateway will
     * take less than was asked.
     */
    public function submitted(ExternalRef $reference): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->expected,
            Some($reference),
            $this->deadline,
            $this->allocation,
            $this->movement,
            $this->collected,
            $this->collectedBy,
        );
    }

    /** Hold this timeout; whatever was held before is superseded and must be cancelled. */
    public function awaitingDeadline(DeadlineId $deadline): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->expected,
            $this->authorization,
            Some($deadline),
            $this->allocation,
            $this->movement,
            $this->collected,
            $this->collectedBy,
        );
    }

    /**
     * Money arrived and an allocation has been commanded for it.
     *
     * @param non-empty-string $gatewayEventId the gateway's identity for this collection — the key
     *                                         that makes a redelivered capture a no-op
     */
    public function collecting(string $gatewayEventId, AllocationId $allocation, Money $amount): self
    {
        $movement = $this->movement->mapOrElse(
            // The first collection opens the movement; every later one grows it, because
            // their facts are indistinguishable on the wire.
            fn(): Option => $this->order->map(static fn(OrderId $order): PendingMovement => PendingMovement::of(
                $order,
                ObligationRef::forOrder($order),
                $amount,
            )),
            static fn(PendingMovement $held): Option => Some($held->expecting($amount)),
        );

        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->expected,
            $this->authorization,
            $this->deadline,
            Some($allocation),
            $movement,
            Some($this->collectedSoFar($amount)),
            [...$this->collectedBy, $gatewayEventId],
        );
    }

    /**
     * The armed timeout has fired, and the flow goes on regardless.
     *
     * A window elapsing is not an outcome. A direct-debit collection that has not been
     * confirmed within the expected window has not failed — banking schemes are slow,
     * and a confirmation days late is ordinary. Closing inbound here would mean money
     * arriving later was never allocated, so the timeout is merely released (it cannot
     * fire twice) and the saga keeps waiting for the gateway to say something real.
     */
    public function deadlinePassed(): self
    {
        return new self(
            $this->phase,
            $this->payment,
            $this->order,
            $this->expected,
            $this->authorization,
            None(),
            $this->allocation,
            $this->movement,
            $this->collected,
            $this->collectedBy,
        );
    }

    /**
     * Nothing further can come in. The saga finishes here only if the money that did
     * come in has already been fully accounted for; otherwise it waits.
     */
    public function closed(): self
    {
        return new self(
            $this->isAccounted() ? PaymentCollectionPhase::Complete : PaymentCollectionPhase::Settling,
            $this->payment,
            $this->order,
            $this->expected,
            $this->authorization,
            None(),
            $this->allocation,
            $this->movement,
            $this->collected,
            $this->collectedBy,
        );
    }

    /**
     * Fold one Allocation fact into the movement, and finish once inbound is closed and
     * nothing is outstanding. Resolving is bundled in so a caller cannot forget it.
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
        $phase = $this->phase === PaymentCollectionPhase::Settling && $accounted->isAccounted()
            ? PaymentCollectionPhase::Complete
            : $this->phase;

        return new self(
            $phase,
            $this->payment,
            $this->order,
            $this->expected,
            $this->authorization,
            $this->deadline,
            $this->allocation,
            Some($accounted),
            $this->collected,
            $this->collectedBy,
        );
    }

    /** True once `billing.payment.initiated` has been folded in; nothing acts before that. */
    public function isStarted(): bool
    {
        return $this->payment->isSome() && $this->order->isSome();
    }

    public function isComplete(): bool
    {
        return $this->phase === PaymentCollectionPhase::Complete;
    }

    /** True when no more money can arrive on this payment. */
    public function isClosed(): bool
    {
        return $this->phase !== PaymentCollectionPhase::Collecting;
    }

    /** True when this gateway collection has already been folded into the expectation. */
    public function hasCollected(string $gatewayEventId): bool
    {
        return Iter\contains($this->collectedBy, $gatewayEventId);
    }

    /** True when nothing has been collected at all — the only state a void may act in. */
    public function hasCollectedNothing(): bool
    {
        return $this->collectedBy === [];
    }

    /**
     * True when everything that could be collected has been. Vacuously false before the
     * payment is known, because an unknown expectation cannot have been met.
     */
    public function isFullyCollected(): bool
    {
        return $this->collected->isSomeAnd(fn(Money $collected): bool => $this->expected->isSomeAnd(
            static fn(Money $expected): bool => $collected->isGreaterThanOrEqualTo($expected),
        ));
    }

    /** True when the Allocation stream has explained everything it was offered. */
    public function isAccounted(): bool
    {
        return $this->movement->mapOrElse(
            static fn(): bool => true,
            static fn(PendingMovement $movement): bool => $movement->isAccounted(),
        );
    }

    /** What the Allocation stream actually applied to the obligation. */
    public function recorded(Money $zero): Money
    {
        return $this->movement->mapOrElse(
            static fn(): Money => $zero,
            static fn(PendingMovement $movement): Money => $movement->recorded,
        );
    }

    /** What the stream could not absorb and spilled as overpayment. */
    public function spilled(Money $zero): Money
    {
        return $this->movement->mapOrElse(
            static fn(): Money => $zero,
            static fn(PendingMovement $movement): Money => $movement->excess,
        );
    }

    private function collectedSoFar(Money $amount): Money
    {
        return $this->collected->mapOrElse(
            static fn(): Money => $amount,
            static fn(Money $collected): Money => $collected->plus($amount),
        );
    }
}
