<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a top-up chargeback saga remembers about one top-up payment: the payment, the
 * balance it funded, and the claim currently open against it.
 *
 * No `TenantId` appears: the tenant lives in the {@see ProcessStateKey}.
 *
 * The balance may be learned before the payment is known to be a top-up: the balance's
 * facts can reach the saga before the payment's do.
 *
 * The payment and the balance outlive every episode. The claim, its dispute id, the
 * resolution and its outcome belong to one episode and are cleared by
 * {@see self::episodeClosed()}, so a later claim on the same payment starts clean.
 * {@see $handled} outlives every episode too: it is what stops a delayed redelivery of
 * an earlier episode's dispute from opening a new one. {@see $queued} holds, in order, the
 * claims that arrived while an episode was still open; the next one opens as soon as the
 * open episode ends.
 */
final readonly class PrepaymentChargebackState
{
    /**
     * @param Option<PaymentId> $payment the top-up payment, once `billing.payment.initiated` has been seen
     * @param Option<CustomerBalanceId> $balance the balance the top-up was credited to
     * @param Option<Money> $claim what the scheme took back in the open episode
     * @param Option<non-empty-string> $dispute the gateway event id of the open episode's `billing.payment.disputed`
     * @param Option<non-empty-string> $resolution the gateway event id of its `billing.payment.dispute_resolved`
     * @param Option<DisputeOutcome> $outcome which way the scheme decided
     * @param list<EventId> $handled every message this process has acted on, for the whole of its life
     * @param list<QueuedTopUpClaim> $queued later claims waiting for the open episode to end, oldest first;
     *                                       empty in state saved before claims could queue
     */
    public function __construct(
        public PrepaymentChargebackPhase $phase,
        public Option $payment,
        public Option $balance,
        public Option $claim,
        public Option $dispute,
        public Option $resolution,
        public Option $outcome,
        public array $handled = [],
        public array $queued = [],
    ) {}

    public static function fresh(): self
    {
        return new self(PrepaymentChargebackPhase::Unstarted, None(), None(), None(), None(), None(), None());
    }

    /** The payment is a top-up; nothing is claimed yet. */
    public function watching(PaymentId $payment): self
    {
        return $this->with(phase: PrepaymentChargebackPhase::Watching, payment: Some($payment));
    }

    /** The balance the top-up was credited to, which any recovery is taken from. */
    public function funded(CustomerBalanceId $balance): self
    {
        return $this->with(balance: Some($balance));
    }

    /**
     * The scheme made a claim. It waits for the balance until a recovery is commanded.
     *
     * @param non-empty-string $dispute
     */
    public function claimed(Money $claim, string $dispute): self
    {
        return $this->with(
            phase: PrepaymentChargebackPhase::AwaitingBalance,
            claim: Some($claim),
            dispute: Some($dispute),
        );
    }

    public function recovering(): self
    {
        return $this->with(phase: PrepaymentChargebackPhase::Recovering);
    }

    public function recovered(): self
    {
        return $this->with(phase: PrepaymentChargebackPhase::Recovered);
    }

    /**
     * @param non-empty-string $resolution
     */
    private function resolved(DisputeOutcome $outcome, string $resolution): self
    {
        return $this->with(resolution: Some($resolution), outcome: Some($outcome));
    }

    public function restoring(): self
    {
        return $this->with(phase: PrepaymentChargebackPhase::Restoring);
    }

    /** The episode is over; the payment and its balance are watched for the next claim. */
    public function episodeClosed(): self
    {
        return new self(
            PrepaymentChargebackPhase::Watching,
            $this->payment,
            $this->balance,
            None(),
            None(),
            None(),
            None(),
            $this->handled,
            $this->queued,
        );
    }

    /**
     * A later claim, raised while an episode is still open, waits its turn.
     *
     * @param non-empty-string $dispute
     */
    public function queue(Money $claim, string $dispute): self
    {
        return $this->with(queued: [...$this->queued, new QueuedTopUpClaim($claim, $dispute)]);
    }

    /**
     * True when this dispute is the open episode's or already waiting, so the same claim
     * delivered again is not queued twice.
     */
    public function hasClaimed(string $dispute): bool
    {
        return (
            $this->dispute->isSomeAnd(static fn(string $open): bool => $open === $dispute)
            || Iter\any($this->queued, static fn(QueuedTopUpClaim $queued): bool => $queued->dispute === $dispute)
        );
    }

    /**
     * True when the most recent claim has been resolved. The payment's facts arrive in
     * order, so a resolution always belongs to the most recent claim: the last one queued,
     * or the open episode's when nothing is queued.
     */
    public function latestIsResolved(): bool
    {
        $latest = $this->queued[Iter\count($this->queued) - 1] ?? null;

        return $latest === null ? $this->resolution->isSome() : $latest->resolution->isSome();
    }

    /**
     * The gateway event id of the most recent claim: the last one queued, or the open
     * episode's when nothing is queued. `None` when no claim is open.
     *
     * @return Option<non-empty-string>
     */
    public function latestDispute(): Option
    {
        $latest = $this->queued[Iter\count($this->queued) - 1] ?? null;

        return $latest === null ? $this->dispute : Some($latest->dispute);
    }

    /**
     * Resolve the most recent claim: see {@see self::latestIsResolved()}.
     *
     * @param non-empty-string $resolution
     */
    public function resolveLatest(DisputeOutcome $outcome, string $resolution): self
    {
        $last = Iter\count($this->queued) - 1;

        if ($last < 0) {
            return $this->resolved($outcome, $resolution);
        }

        return $this->with(queued: [
            ...Vec\take($this->queued, $last),
            $this->queued[$last]->resolved($outcome, $resolution),
        ]);
    }

    /**
     * Open the oldest waiting claim as the episode, carrying any resolution it already has.
     * Called only once the previous episode has closed and something is waiting.
     */
    public function nextQueued(): self
    {
        $next = $this->queued[0];

        return new self(
            PrepaymentChargebackPhase::AwaitingBalance,
            $this->payment,
            $this->balance,
            Some($next->claim),
            Some($next->dispute),
            $next->resolution,
            $next->outcome,
            $this->handled,
            Vec\drop($this->queued, 1),
        );
    }

    /** Remember a message as acted on. Idempotent. */
    public function handled(EventId $event): self
    {
        if ($this->hasHandled($event)) {
            return $this;
        }

        return $this->with(handled: [...$this->handled, $event]);
    }

    public function hasHandled(EventId $event): bool
    {
        return Iter\any($this->handled, static fn(EventId $seen): bool => $seen->equals($event));
    }

    /**
     * @param Option<PaymentId>|null $payment
     * @param Option<CustomerBalanceId>|null $balance
     * @param Option<Money>|null $claim
     * @param Option<non-empty-string>|null $dispute
     * @param Option<non-empty-string>|null $resolution
     * @param Option<DisputeOutcome>|null $outcome
     * @param list<EventId>|null $handled
     * @param list<QueuedTopUpClaim>|null $queued
     */
    private function with(
        ?PrepaymentChargebackPhase $phase = null,
        ?Option $payment = null,
        ?Option $balance = null,
        ?Option $claim = null,
        ?Option $dispute = null,
        ?Option $resolution = null,
        ?Option $outcome = null,
        ?array $handled = null,
        ?array $queued = null,
    ): self {
        return new self(
            $phase ?? $this->phase,
            $payment ?? $this->payment,
            $balance ?? $this->balance,
            $claim ?? $this->claim,
            $dispute ?? $this->dispute,
            $resolution ?? $this->resolution,
            $outcome ?? $this->outcome,
            $handled ?? $this->handled,
            $queued ?? $this->queued,
        );
    }
}
