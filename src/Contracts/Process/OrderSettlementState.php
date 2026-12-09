<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Psl\Iter;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What an order-settlement saga remembers about one order: its frozen amount due, the
 * payment deadline it holds, any balance funding it, and every piece of
 * money it has taken ownership of on the way to the order's Allocation stream.
 *
 * No `TenantId` appears: the tenant lives in the {@see ProcessStateKey}.
 *
 * The flow has three stages. While collecting (suspended or not, and awaiting an advance's
 * allocation or not) the process owns getting the order paid. Once the order is paid
 * ({@see SettlementPhase::Paid}), or has been told to expire ({@see SettlementPhase::Expiring}),
 * collection is over, but one-shot payments naming the order are still
 * followed, because a chargeback or a clawback can take funding back and the customer's next
 * payment then has to reach the order. Once the order is final ({@see self::isSettled()}) the
 * flow has run out.
 *
 * Two questions are kept apart. {@see self::isSettled()} says the flow itself has run out;
 * {@see self::isHoldingFunding()} says money this process owns is still unaccounted for. The
 * process is complete only when it is settled and holds nothing, because an order settled by
 * one source says nothing about another source's money still in flight.
 */
final readonly class OrderSettlementState
{
    /**
     * @param Option<OrderId> $order `None` until `billing.order.placed` has been seen
     * @param Option<Money> $amountDue the order's frozen total, as snapshotted at placement
     * @param Option<DeadlineId> $deadline the payment deadline currently armed, if any
     * @param Option<CustomerBalanceId> $balance the balance stream this order drew on, if any
     * @param Option<Money> $offered what that stream was asked for, until it has answered
     * @param list<non-empty-string> $applications envelope event ids of the balance applications folded in
     * @param list<non-empty-string> $funders payment ids of the one-shot payments funding this order
     * @param list<non-empty-string> $collectedBy "{payment}|{gatewayEventId}" of the captures taken on
     * @param list<PendingFunding> $awaiting owned value not yet offered to an obligation
     * @param list<non-empty-string> $terminated payment ids of the funders that have captured or failed
     * @param Option<AllocationId> $allocation the stream this process commanded, and the only one
     *                                         whose facts may acknowledge it
     * @param array<non-empty-string, PendingMovement> $movements one per funding source key, awaiting
     *                                                            the stream's own answer
     * @param bool $drawOwed a balance-first draw that has yet to be made, because the placement
     *                       message had to carry the bound that placed money instead
     * @param Option<ShortfallClaim> $shortfall the claim this process asked the balance to record for
     *                                          what it could not cover, if any. State saved without it
     *                                          rebuilds as `None`
     * @param bool $suspended whether you have suspended the order's settlement, as the newest
     *                        suspension fact seen says. It survives an advance landing, so a
     *                        resume can still re-arm the deadline. State saved without it
     *                        rebuilds as not suspended
     * @param int<0, max> $suspensionVersion the order-stream version of the newest suspension
     *                                       or resume applied, 0 before either; an older or
     *                                       repeated one changes nothing
     * @param bool $expiryHeld whether the payment deadline passed while the order's remainder was
     *                         claimed on a balance, so the order is to be asked to expire once the
     *                         claim is written off or released. State saved without it rebuilds as
     *                         not held
     */
    public function __construct(
        public SettlementPhase $phase,
        public Option $order,
        public Option $amountDue,
        public Option $deadline,
        public Option $balance,
        public Option $offered,
        public array $applications,
        public array $funders,
        public array $collectedBy,
        public array $awaiting,
        public array $terminated,
        public Option $allocation,
        public array $movements,
        public bool $drawOwed,
        public Option $shortfall = new None(),
        public bool $suspended = false,
        public int $suspensionVersion = 0,
        public bool $expiryHeld = false,
    ) {}

    /** A process that has seen nothing yet. */
    public static function fresh(): self
    {
        return new self(
            SettlementPhase::Collecting,
            None(),
            None(),
            None(),
            None(),
            None(),
            [],
            [],
            [],
            [],
            [],
            None(),
            [],
            false,
            None(),
            false,
            0,
        );
    }

    /**
     * Collection begins, under `$deadline`, or under none when you suspended the order's
     * settlement before its placement reached this process.
     */
    public function started(OrderId $order, Money $amountDue, ?DeadlineId $deadline): self
    {
        return $this->with(
            phase: SettlementPhase::Collecting,
            order: Some($order),
            amountDue: Some($amountDue),
            deadline: Option::from($deadline),
        );
    }

    /** True once `billing.order.placed` has been folded in; nothing acts before that. */
    public function isStarted(): bool
    {
        return $this->order->isSome();
    }

    /**
     * True when a suspension or resume at this order-stream version is newer than the last one
     * applied. Dispatch is at-least-once and unordered, so only the newest may act.
     */
    public function isNewerSuspensionFact(int $version): bool
    {
        return $version > $this->suspensionVersion;
    }

    /**
     * You suspended the order's settlement: the payment deadline is withdrawn.
     *
     * A process told to expire the order goes back to collecting. The order refuses to expire
     * while its settlement is suspended, and it could only have recorded the suspension while it
     * was live, so the expiry this process commanded was, or will be, refused.
     *
     * @param int<0, max> $version
     */
    public function suspendedAt(int $version): self
    {
        return $this->with(
            phase: $this->phase === SettlementPhase::Expiring ? SettlementPhase::Collecting : $this->phase,
            deadline: None(),
            suspended: true,
            suspensionVersion: $version,
        );
    }

    /**
     * You resumed the order's settlement. Whether a deadline is re-armed is the process's call.
     *
     * A process told to expire the order goes back to collecting, for the reason
     * {@see self::suspendedAt()} gives: the order was suspended when it refused that expiry, or
     * it will expire and `billing.order.expired` closes this process as usual.
     *
     * @param int<0, max> $version
     */
    public function resumedAt(int $version): self
    {
        return $this->with(
            phase: $this->phase === SettlementPhase::Expiring ? SettlementPhase::Collecting : $this->phase,
            suspended: false,
            suspensionVersion: $version,
        );
    }

    /** A fresh payment deadline is armed after you resumed. */
    public function rearmed(DeadlineId $deadline): self
    {
        return $this->with(deadline: Some($deadline), expiryHeld: false);
    }

    /**
     * The payment deadline passed while the order's remainder was claimed on a balance. The
     * order stays open, and collecting, while the claim does: the claim is the instruction to
     * settle a receivable the ledger still holds. The deadline is dropped, and the order is
     * asked to expire once the claim is closed by a write-off or a release.
     */
    public function expiryHeldByClaim(): self
    {
        return $this->with(deadline: None(), expiryHeld: true);
    }

    /**
     * A lender's advance landed; Allocation now has to settle the obligation. Any armed deadline
     * stays armed: until `billing.order.marked_paid` proves the advance actually settled this
     * order, expiry remains a legitimate outcome, and disarming early would leave an
     * unfunded order with nothing watching it.
     */
    public function awaitingAllocation(): self
    {
        return $this->with(phase: SettlementPhase::AwaitingAllocation);
    }

    /**
     * The order has been paid. Collection is over: the deadline is dropped and a draw that
     * was only owed is dropped, for the reasons {@see self::completed()} gives. Everything
     * in flight survives, and the process goes on following one-shot payments that name the
     * order, so a payment taken after a chargeback or a clawback still reaches it.
     */
    public function paid(): self
    {
        return $this->with(phase: SettlementPhase::Paid, deadline: None(), drawOwed: false);
    }

    /**
     * The payment deadline fired and the order has been told to expire. Collection is over, and
     * the deadline and a draw that was only owed are dropped, for the reasons
     * {@see self::completed()} gives. The process is not settled yet: the order can refuse the
     * expiry because it was paid a moment earlier, and only `billing.order.expired` proves it is final.
     * Until then payments naming the order are still followed, and a late `billing.order.marked_paid`
     * moves the process to {@see SettlementPhase::Paid} as usual.
     */
    public function expiring(): self
    {
        return $this->with(phase: SettlementPhase::Expiring, deadline: None(), drawOwed: false, expiryHeld: false);
    }

    /**
     * The flow has run out: the order is final (completed or refunded), expired, or was
     * placed with nothing to pay.
     *
     * Owned value it has not yet placed is deliberately kept, and so is every movement still
     * waiting on its stream: money that was in flight when the order became final still has to
     * reach an obligation, and Allocation, not this saga, decides that it is an overpayment.
     *
     * A draw that was still only *owed* is the one thing dropped. An intention is not money:
     * there is nothing to account for and nothing to lose, and putting it now would debit the
     * customer's credit against an obligation that is already settled — the very outcome
     * balance-first exists to reach by a cheaper route. The distinction is exactly
     * issued-versus-unissued: {@see $offered} survives, {@see $drawOwed} does not.
     */
    public function completed(): self
    {
        return $this->with(phase: SettlementPhase::Complete, deadline: None(), drawOwed: false);
    }

    /**
     * True once collection is over: the order has been told to expire, has been paid, or is
     * final. From then on the process asks the customer for nothing (no fallback request, no
     * draw) and takes on, of the customer's balance, only the answer to a draw it made itself.
     */
    public function isCollectionOver(): bool
    {
        return (
            $this->phase === SettlementPhase::Expiring
            || $this->phase === SettlementPhase::Paid
            || $this->phase === SettlementPhase::Complete
        );
    }

    /**
     * True once the flow itself has run out, whatever it may still be holding. A paid order
     * is not settled in this sense: it can still fall back and be paid again.
     */
    public function isSettled(): bool
    {
        return $this->phase === SettlementPhase::Complete;
    }

    /**
     * True while any money this process owns is still unaccounted for, in any of the ways
     * listed below.
     *
     * The distinction from {@see self::isSettled()} is what stops a runner discarding a
     * process that still has work only *it* can do — and the state that would be lost is
     * exactly the state that knows where the money goes. An order settled by one source
     * says nothing about another source's money still in flight.
     *
     * - a balance was asked for money and has not answered ({@see $offered});
     * - a draw is still owed on the remainder ({@see $drawOwed});
     * - value is held that no stream has been named for yet ({@see $awaiting});
     * - a payment was opened to fund this order and has neither captured nor failed;
     * - an offer was made to Allocation and the stream has not said what it did with it;
     * - a claim was asked of the balance and has not been recorded and then settled or
     *   released in full ({@see $shortfall}), because credit the balance has already applied
     *   to it may still be on its way here.
     */
    public function isHoldingFunding(): bool
    {
        return (
            $this->offered->isSome()
            || $this->drawOwed
            || $this->hasPendingFunder()
            || $this->hasFundingInFlight()
            || $this->shortfall->isSomeAnd(static fn(ShortfallClaim $claim): bool => $claim->isOpen())
        );
    }

    /** This much of the order was beyond the balance, and the balance was asked to claim it. */
    public function claimingShortfall(CustomerBalanceId $balance, Money $amount): self
    {
        return $this->with(shortfall: Some(ShortfallClaim::asked($balance, $amount)));
    }

    /**
     * Fold a fact about this process's claim into it. A process that asked for no claim has
     * nothing to fold it into, and is left as it was.
     *
     * @param callable(ShortfallClaim): ShortfallClaim $change
     */
    public function claim(callable $change): self
    {
        return $this->with(shortfall: $this->shortfall->map($change));
    }

    /**
     * An application fact this process has dealt with without taking it on, remembered so a
     * redelivery is not dealt with twice.
     */
    public function noted(EventId $event): self
    {
        return $this->with(applications: [...$this->applications, $event->value]);
    }

    /**
     * New credit paid this much of the claim, in this application fact. The fact is
     * remembered with the other applications, so a redelivery is not counted twice.
     */
    public function shortfallSettled(EventId $event, Money $paid): self
    {
        return $this->claim(
            static fn(ShortfallClaim $claim): ShortfallClaim => $claim->settledBy($paid),
        )->with(applications: [...$this->applications, $event->value]);
    }

    /**
     * True while money this process owns has yet to be explained by the Allocation stream — either
     * held and not yet offered ({@see $awaiting}), or offered and not yet answered for.
     *
     * The two halves matter equally to anything derived from {@see self::funded()}, which counts
     * only what the stream RECORDED: money in either state is money that has arrived but does not
     * show up there yet, so a remainder computed while it is in flight is computed as though it
     * had never arrived.
     */
    public function hasFundingInFlight(): bool
    {
        return $this->awaiting !== [] || $this->hasUnaccountedMovement();
    }

    /** True while a payment opened to fund this order has neither captured nor failed. */
    public function hasPendingFunder(): bool
    {
        return Iter\any($this->funders, fn(string $payment): bool => !Iter\contains($this->terminated, $payment));
    }

    /** True while an Allocation stream has yet to answer for something this process offered it. */
    public function hasUnaccountedMovement(): bool
    {
        return Iter\any($this->movements, static fn(PendingMovement $movement): bool => !$movement->isAccounted());
    }

    /**
     * This much internal credit was asked of this balance stream. Both halves are kept:
     * the stream is what makes a later `billing.balance.applied_to_order` provably ours, and the
     * amount is what a shortfall is measured against.
     */
    public function offering(CustomerBalanceId $balance, Money $offered): self
    {
        return $this->with(balance: Some($balance), offered: Some($offered));
    }

    /**
     * The balance answered. The offer is cleared because it has been settled one way or
     * the other — a second application on the same stream is new money, not this one
     * arriving again, and measuring it against a spent offer would invent a shortfall.
     */
    public function applied(EventId $event): self
    {
        return $this->with(offered: None(), applications: [...$this->applications, $event->value]);
    }

    /** True when this application fact has already been folded in. */
    public function hasApplied(EventId $event): bool
    {
        return Iter\contains($this->applications, $event->value);
    }

    /** A one-shot payment that funds this order — its captures are this saga's to allocate. */
    public function fundedBy(PaymentId $payment): self
    {
        return $this->with(funders: [...$this->funders, $payment->value]);
    }

    /** True when this payment is one this order's collection knows about. */
    public function isFundedBy(PaymentId $payment): bool
    {
        return Iter\contains($this->funders, $payment->value);
    }

    /**
     * True once this funder has captured or failed. Delivery is at-least-once, so
     * this is what stops a redelivered decline reporting a second dead end.
     */
    public function hasTerminated(PaymentId $payment): bool
    {
        return Iter\contains($this->terminated, $payment->value);
    }

    /**
     * This gateway capture has been taken on; a redelivery must not take it on twice.
     *
     * @param non-empty-string $gatewayEventId the gateway's own identity for the capture
     */
    public function collected(PaymentId $payment, string $gatewayEventId): self
    {
        return $this->with(collectedBy: [...$this->collectedBy, self::captureKey($payment, $gatewayEventId)]);
    }

    /**
     * True when this gateway capture has already been taken on.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function hasCollected(PaymentId $payment, string $gatewayEventId): bool
    {
        return Iter\contains($this->collectedBy, self::captureKey($payment, $gatewayEventId));
    }

    /** Hold value that cannot be offered to an obligation yet. */
    public function awaitingPlacement(PendingFunding $funding): self
    {
        return $this->with(awaiting: [...$this->awaiting, $funding]);
    }

    /**
     * Everything held has been offered to this stream, and each offer is now waiting on the
     * stream's own answer.
     *
     * Offers accumulate per funding source rather than per fact, because that is how
     * their acknowledgements arrive: two captures of one payment, or two draws on one
     * balance, produce `billing.allocation.recorded` facts that are indistinguishable on the wire —
     * same stream, same source, and amounts that need not match either offer, since
     * Allocation caps what it is given. One movement per source, accounted to an exact
     * total, is the only reading that cannot be fooled by that.
     *
     * @param list<PendingFunding> $offers what was actually commanded, which is not always
     *                                     everything held — a non-positive amount moves no money
     */
    public function offeredTo(AllocationId $allocation, ObligationRef $obligation, array $offers): self
    {
        $movements = $this->movements;

        foreach ($offers as $offer) {
            $key = $offer->source->key();
            $held = $movements[$key] ?? null;
            $movements[$key] = $held === null
                ? PendingMovement::of($obligation->order, $obligation, $offer->amount)
                : $held->expecting($offer->amount);
        }

        return $this->with(awaiting: [], allocation: Some($allocation), movements: $movements);
    }

    /**
     * Fold one Allocation fact into the movement for the source it names. A fact for a
     * source this process never offered from — a lender advance, another order's
     * payment — leaves everything untouched.
     *
     * So does a fact for a movement the stream has already explained in full. Other sagas and
     * the consumer allocate under the same funding sources after the order is paid: a won
     * dispute restores the original capture under its payment, and credit you apply by hand
     * is allocated under the balance it came from. Those facts answer offers this process
     * never made, and counting them would leave its own movement over-explained, and the
     * process open, for good.
     *
     * @param callable(PendingMovement): PendingMovement $accounting
     */
    public function account(FundingSourceRef $source, callable $accounting): self
    {
        $held = $this->movements[$source->key()] ?? null;

        if ($held === null || $held->isAccounted()) {
            return $this;
        }

        return $this->with(movements: [...$this->movements, $source->key() => $accounting($held)]);
    }

    /** A funder has captured or failed; nothing further can come in on it. */
    public function funderTerminated(PaymentId $payment): self
    {
        if (Iter\contains($this->terminated, $payment->value)) {
            return $this;
        }

        return $this->with(terminated: [...$this->terminated, $payment->value]);
    }

    /** A balance-first draw is still owed, on whatever the order has left to fund. */
    public function owingDraw(): self
    {
        return $this->with(drawOwed: true);
    }

    /** The draw has been put (or found to be pointless); nothing further is owed. */
    public function drawMade(): self
    {
        return $this->with(drawOwed: false);
    }

    /**
     * What the Allocation stream has actually applied on this process's behalf — the figure a
     * deferred balance draw is capped against, so it offers the customer's credit for the
     * remainder rather than for the whole order all over again.
     */
    public function funded(Money $zero): Money
    {
        $funded = $zero;

        foreach ($this->movements as $movement) {
            $funded = $funded->plus($movement->recorded);
        }

        return $funded;
    }

    /**
     * A capture's identity is the pair, never the gateway id alone.
     *
     * This process is scoped to an ORDER and may follow several payment streams at once — a
     * split across two cards, a retry after a failure. A gateway event id is unique only
     * within the payment it was issued for, so keying on it alone lets the second payment's
     * capture look like a redelivery of the first and be silently discarded: real money,
     * never allocated, with no fact anywhere recording that it was dropped.
     *
     * @param non-empty-string $gatewayEventId
     *
     * @return non-empty-string
     */
    private static function captureKey(PaymentId $payment, string $gatewayEventId): string
    {
        return "{$payment->value}|{$gatewayEventId}";
    }

    /**
     * Copy with the named fields replaced. Seventeen positional arguments is exactly the shape
     * a transposed pair of `Option`s hides in, and every one of these fields decides
     * whether money moves.
     *
     * @param Option<OrderId>|null $order
     * @param Option<Money>|null $amountDue
     * @param Option<DeadlineId>|null $deadline
     * @param Option<CustomerBalanceId>|null $balance
     * @param Option<Money>|null $offered
     * @param list<non-empty-string>|null $applications
     * @param list<non-empty-string>|null $funders
     * @param list<non-empty-string>|null $collectedBy
     * @param list<PendingFunding>|null $awaiting
     * @param list<non-empty-string>|null $terminated
     * @param Option<AllocationId>|null $allocation
     * @param array<non-empty-string, PendingMovement>|null $movements
     * @param Option<ShortfallClaim>|null $shortfall
     * @param int<0, max>|null $suspensionVersion
     */
    private function with(
        ?SettlementPhase $phase = null,
        ?Option $order = null,
        ?Option $amountDue = null,
        ?Option $deadline = null,
        ?Option $balance = null,
        ?Option $offered = null,
        ?array $applications = null,
        ?array $funders = null,
        ?array $collectedBy = null,
        ?array $awaiting = null,
        ?array $terminated = null,
        ?Option $allocation = null,
        ?array $movements = null,
        ?bool $drawOwed = null,
        ?Option $shortfall = null,
        ?bool $suspended = null,
        ?int $suspensionVersion = null,
        ?bool $expiryHeld = null,
    ): self {
        return new self(
            $phase ?? $this->phase,
            $order ?? $this->order,
            $amountDue ?? $this->amountDue,
            $deadline ?? $this->deadline,
            $balance ?? $this->balance,
            $offered ?? $this->offered,
            $applications ?? $this->applications,
            $funders ?? $this->funders,
            $collectedBy ?? $this->collectedBy,
            $awaiting ?? $this->awaiting,
            $terminated ?? $this->terminated,
            $allocation ?? $this->allocation,
            $movements ?? $this->movements,
            $drawOwed ?? $this->drawOwed,
            $shortfall ?? $this->shortfall,
            $suspended ?? $this->suspended,
            $suspensionVersion ?? $this->suspensionVersion,
            $expiryHeld ?? $this->expiryHeld,
        );
    }
}
