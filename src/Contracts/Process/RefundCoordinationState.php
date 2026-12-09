<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use Psl\Dict;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a refund-coordination saga remembers: the payment whose charge is being refunded,
 * the order that charge funded, and every refund raised against it.
 *
 * No `TenantId` appears: the tenant lives in the {@see ProcessStateKey}.
 *
 * ## Why this is keyed on the payment and not on the refund
 *
 * A refund names its charge — `RefundedCharge` carries a {@see PaymentId} — but it never
 * names an order, and neither does any event on the Refund stream. Yet reversing the
 * allocation is impossible without one, because the read-side bound a reversal needs is
 * asked *per obligation*.
 *
 * The only place that link exists is `billing.payment.initiated`, which carries the order. So the
 * saga is scoped to the payment: that is the one identity both the Payment stream and a
 * refund's own payload can name, and it is therefore the only scope under which a refund can
 * ever discover what it is reversing. A refund-scoped process would be created by
 * `billing.refund.requested`, long after `billing.payment.initiated` had passed it by, and would have nothing
 * to bound against.
 *
 * The consequence is that one instance carries several refunds — which is right anyway,
 * since a charge may be refunded repeatedly up to the amount captured.
 */
final readonly class RefundCoordinationState
{
    /**
     * @param Option<PaymentId> $payment `None` until `billing.payment.initiated` has been seen
     * @param Option<OrderId> $order the order the refunded charge funded
     * @param array<non-empty-string, PendingRefund> $refunds refund id => refund, in the order raised
     * @param list<EventId> $accountedBy every reversal fact already folded in, across ALL refunds
     */
    public function __construct(
        public Option $payment,
        public Option $order,
        public array $refunds,
        public array $accountedBy = [],
    ) {}

    public static function fresh(): self
    {
        return new self(None(), None(), []);
    }

    /** The payment and the order it funded are known; no refund has been raised yet. */
    public function watching(PaymentId $payment, OrderId $order): self
    {
        return new self(Some($payment), Some($order), $this->refunds, $this->accountedBy);
    }

    /** Record, or replace, one refund. */
    public function with(PendingRefund $refund): self
    {
        return new self(
            $this->payment,
            $this->order,
            [...$this->refunds, $refund->refund->value => $refund],
            $this->accountedBy,
        );
    }

    /**
     * Remember that this reversal fact has been counted — process-wide, not per refund.
     *
     * Per-refund dedupe is not enough, and the hole it leaves moves money. Two outstanding refunds
     * of the same amount against the same obligation produce reversal facts nothing can tell
     * apart, so the first fact settles refund A. Redelivered, it no longer matches A (A is no
     * longer outstanding) but *does* match B — whose own movement has never seen this event id —
     * and would settle B on a reversal that happened once. One shared record of what has been
     * counted prevents that.
     */
    public function accounted(EventId $event): self
    {
        return new self($this->payment, $this->order, $this->refunds, [...$this->accountedBy, $event]);
    }

    /** True when this reversal fact has already been counted against some refund. */
    public function hasAccountedFor(EventId $event): bool
    {
        return Iter\any($this->accountedBy, static fn(EventId $seen): bool => $seen->equals($event));
    }

    /** True once `billing.payment.initiated` has been folded in; nothing acts before that. */
    public function isStarted(): bool
    {
        return $this->payment->isSome() && $this->order->isSome();
    }

    /**
     * The refund with this identity, if this saga is following it.
     *
     * @return Option<PendingRefund>
     */
    public function refund(RefundId $refund): Option
    {
        return Option::from($this->refunds[$refund->value] ?? null);
    }

    public function tracks(RefundId $refund): bool
    {
        return Iter\contains_key($this->refunds, $refund->value);
    }

    /**
     * Every refund the gateway has paid out but whose reversal could not be commanded yet, in the
     * order raised — the work to resume the moment `billing.payment.initiated` supplies the missing order.
     *
     * @return list<PendingRefund>
     */
    public function awaitingReversal(): array
    {
        return Vec\values(Dict\filter(
            $this->refunds,
            static fn(PendingRefund $refund): bool => $refund->awaitsReversal(),
        ));
    }

    /**
     * Every refund still waiting for its reversal to be acknowledged, in the order raised.
     *
     * A reversal fact carries only its source, obligation and amount, so two overlapping
     * refunds of equal size produce facts nothing can tell apart. Matching the first
     * outstanding refund whose commanded `(obligation, amount)` the fact reproduces exactly
     * is therefore both the best available answer and a correct one: where the facts are
     * genuinely indistinguishable the refunds are too, so either assignment yields the same
     * totals and the same settlements.
     *
     * @return list<PendingRefund>
     */
    public function reversing(): array
    {
        return Vec\values(Dict\filter(
            $this->refunds,
            static fn(PendingRefund $refund): bool => $refund->isReversing(),
        ));
    }
}
