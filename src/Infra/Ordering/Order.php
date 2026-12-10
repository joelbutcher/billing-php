<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderAggregateRoot;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\CreditNotePolicy;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderDiscountApplied;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdjusted;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineRemoved;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPaymentDeadlineSet;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Ordering\LineReliefPolicy;
use JoelButcher\Billing\Core\Ordering\OrderAllocationPolicy;
use JoelButcher\Billing\Core\Ordering\OrderLifecycle;
use JoelButcher\Billing\Core\Ordering\OrderPolicy;
use Psl\Vec;
use Superscript\Monads\Option\Option;

/**
 * The EventSauce aggregate root behind {@see OrderAggregateRoot}.
 *
 * Each command method checks through {@see OrderPolicy}, {@see CreditNotePolicy}
 * or {@see OrderLifecycle} before it records anything. A failed check throws a
 * `DomainException` first, so a refused command leaves the order's history
 * untouched.
 */
final class Order implements OrderAggregateRoot
{
    /** @use AggregateRootBehaviour<OrderId> */
    use AggregateRootBehaviour;

    private OrderState $state;

    private OrderOrigin $origin;

    private CustomerId $customerId;

    private Currency $currency;

    /** @var array<string, OrderLine> */
    private array $lines = [];

    /** @var list<DiscountSnapshot> */
    private array $discounts = [];

    /**
     * Already-credited net, keyed by the original line id it was credited against.
     *
     * @var array<string, Money>
     */
    private array $creditedNetByLine = [];

    /**
     * Already-credited tax, keyed by original line id then by tax code.
     *
     * @var array<string, array<string, Money>>
     */
    private array $creditedTaxByLine = [];

    /**
     * Every relief recorded against this order's own lines, keyed by line id then by
     * the relief's identity ({@see RelievingDocument::key()}), so a redelivered one is
     * recognised.
     *
     * @var array<string, array<string, OrderLineCredited>>
     */
    private array $reliefs = [];

    private ?Money $amountDue = null;

    private ?Instant $placedAt = null;

    /**
     * What the order has been funded in all, as of the last time it was marked paid
     * or partially paid: what its allocation held then, plus what it had already
     * given back. A refund reverses allocation, so the allocation alone undercounts
     * an order refunded and then funded again.
     */
    private ?Money $funded = null;

    /** The running refunded total the order last recorded, less any refund reversed since. */
    private ?Money $refunded = null;

    private ?OrderTotals $netCredit = null;

    private bool $settlementSuspended = false;

    private ?DeadlineId $paymentDeadlineId = null;

    private ?Instant $paymentDeadlineAt = null;

    public static function draft(DraftOrder $command): self
    {
        $order = new self($command->orderId);
        $order->recordThat(new OrderDrafted($command->customerId, $command->origin, $command->currency));

        return $order;
    }

    public function addLine(OrderLine $line): void
    {
        OrderPolicy::assertLineCanBeAdded($this->state, $this->origin, $this->currency, $this->lines, $line);

        $this->recordThat(new OrderLineAdded($line));
    }

    /**
     * Credit a line that was already charged, bounded by what is left creditable
     * on it. The guard is here, on the aggregate, because "cannot credit more
     * than was originally charged" is the invariant that keeps every credited
     * line from going below zero. Every downstream tax and reporting projection
     * is built on it holding, so it cannot live in a projection.
     *
     * {@see $position} is supplied by the caller, not queried: read it from the
     * original order's {@see self::creditPosition()}. Credits already on this
     * order's stream are added to it, so siblings on the same note are caught
     * here. Credits on other documents are counted by the original order: record
     * this credit there with {@see self::recordLineCredit()} before you persist
     * this note.
     *
     * @param list<TaxTotal> $taxes the tax credited with `$net`, one entry per code; see {@see CreditNotePolicy::creditLine()}
     * @param non-empty-string $description
     */
    public function creditLine(
        LineId $lineId,
        CreditableLine $position,
        Money $net,
        array $taxes,
        string $description,
    ): void {
        $originalLine = $position->credits->line->value;

        $position = CreditNotePolicy::reconcileCreditedPosition(
            $position,
            $this->creditedNetByLine[$originalLine] ?? Money::zero($position->chargedNet->getCurrency()),
            $this->creditedTaxByLine[$originalLine] ?? [],
        );

        $line = CreditNotePolicy::creditLine(
            $this->state,
            $this->origin,
            $this->currency,
            $lineId,
            $position,
            $net,
            $taxes,
            $description,
        );

        $this->recordThat(new OrderCreditLineAdded($line, $position->credits));
    }

    public function recordLineCredit(LineId $lineId, Money $net, array $taxes, RelievingDocument $relievedBy): void
    {
        $recorded = $this->reliefs[$lineId->value][$relievedBy->key()] ?? null;

        // A redelivered relief records nothing, so a handler that failed after persisting
        // this order can be retried whole.
        if ($recorded !== null) {
            LineReliefPolicy::assertRedelivery($recorded, $net, $taxes, $relievedBy);

            return;
        }

        LineReliefPolicy::assertFits($this->creditPosition($lineId), $net, $taxes);

        $this->recordThat(new OrderLineCredited($lineId, $net, $taxes, $relievedBy));
    }

    public function creditPosition(LineId $lineId, ?RelievingDocument $before = null): CreditableLine
    {
        return LineReliefPolicy::position(
            $this->state,
            $this->placedAt,
            $this->aggregateRootId(),
            $this->lines,
            $lineId,
            Vec\values($this->reliefs[$lineId->value] ?? []),
            $before,
        );
    }

    public function removeLine(LineId $lineId): void
    {
        OrderPolicy::assertLineCanBeRemoved($this->state, $this->lines, $lineId);

        $this->recordThat(new OrderLineRemoved($lineId));
    }

    public function adjustLine(OrderLine $line): void
    {
        OrderPolicy::assertLineCanBeAdjusted($this->state, $this->origin, $this->currency, $this->lines, $line);

        $this->recordThat(new OrderLineAdjusted($line));
    }

    public function applyDiscount(DiscountSnapshot $discount): void
    {
        OrderPolicy::assertDiscountCanBeApplied($this->state, $this->currency, $discount);

        $this->recordThat(new OrderDiscountApplied($discount));
    }

    public function place(Instant $placedAt): void
    {
        $pricing = OrderPolicy::priceForPlacement($this->state, $this->origin, $this->lines, $this->discounts);

        $this->recordThat(new OrderPlaced($pricing->totals, $placedAt));

        // Placement is the primary fact; the credit is a consequence of it, so it is
        // recorded second and never instead. Both are records, so guard-first holds.
        if ($pricing->netsToCredit()) {
            $this->recordThat(new OrderNettedToCredit($pricing->creditExcess));
        }
    }

    public function setPaymentDeadline(DeadlineId $deadlineId, Instant $deadlineAt): void
    {
        OrderPolicy::assertPaymentDeadlineCanBeSet($this->state);

        $this->recordThat(new OrderPaymentDeadlineSet($deadlineId, $deadlineAt));
    }

    public function expire(Instant $expiredAt): void
    {
        OrderLifecycle::transitionTo($this->state, OrderState::Expired, 'expire');
        OrderPolicy::assertCanExpire($this->settlementSuspended);

        $this->recordThat(new OrderExpired($expiredAt));
    }

    public function suspendSettlement(): void
    {
        OrderPolicy::assertSettlementCanBeSuspended($this->state, $this->settlementSuspended);

        $this->recordThat(new OrderSettlementSuspended());
    }

    public function resumeSettlement(): void
    {
        OrderPolicy::assertSettlementCanBeResumed($this->state, $this->settlementSuspended);

        $this->recordThat(new OrderSettlementResumed());
    }

    public function cancel(): void
    {
        OrderLifecycle::transitionTo($this->state, OrderState::Cancelled, 'cancel');

        $this->recordThat(new OrderCancelled());
    }

    public function markPartiallyPaid(Money $amountAllocated): void
    {
        OrderPolicy::assertCanBeMarkedPartiallyPaid(
            $this->state,
            $this->currency,
            $this->amountDue(),
            $amountAllocated,
        );

        $this->recordThat(new OrderMarkedPartiallyPaid($amountAllocated));
    }

    public function markPaid(Money $amountAllocated): void
    {
        OrderPolicy::assertCanBeMarkedPaid($this->state, $this->currency, $this->amountDue(), $amountAllocated);

        $this->recordThat(new OrderMarkedPaid($amountAllocated));
    }

    public function markUnpaid(): void
    {
        OrderPolicy::assertCanBeMarkedUnpaid($this->state);

        $this->recordThat(new OrderMarkedUnpaid());
    }

    public function markPartiallyRefunded(Money $amountRefunded): void
    {
        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            $this->state,
            $this->currency,
            $this->funded ?? Money::zero($this->currency),
            $this->refunded ?? Money::zero($this->currency),
            $amountRefunded,
        );

        $this->recordThat(new OrderMarkedPartiallyRefunded($amountRefunded));
    }

    public function markRefunded(Money $amountRefunded): void
    {
        OrderPolicy::assertCanBeMarkedRefunded(
            $this->state,
            $this->currency,
            $this->funded ?? Money::zero($this->currency),
            $this->refunded ?? Money::zero($this->currency),
            $amountRefunded,
        );

        $this->recordThat(new OrderMarkedRefunded($amountRefunded));
    }

    public function complete(): void
    {
        OrderLifecycle::transitionTo($this->state, OrderState::Completed, 'complete');

        $this->recordThat(new OrderCompleted());
    }

    public function state(): OrderState
    {
        return $this->state;
    }

    public function customerId(): CustomerId
    {
        return $this->customerId;
    }

    /**
     * @return Option<Money>
     */
    public function amountDue(): Option
    {
        return Option::from($this->amountDue);
    }

    /**
     * What the order has been funded in all: what its allocation held when it was
     * last marked paid or partially paid, plus everything it has given back since.
     * A refund is bounded by it, and an order is refunded when its refunded total
     * reaches it. `None` until the order is first marked funded.
     *
     * @return Option<Money>
     */
    public function funded(): Option
    {
        return Option::from($this->funded);
    }

    /**
     * The running refunded total the order last recorded, which the next
     * `markPartiallyRefunded()` or `markRefunded()` must exceed. A refund the
     * provider reverses gives its allocation back, and marking the order paid or
     * partially paid again from a refund state takes that much off the total.
     * `None` until the order is first refunded.
     *
     * @return Option<Money>
     */
    public function refunded(): Option
    {
        return Option::from($this->refunded);
    }

    /**
     * The excess this document owed back to the customer at placement, if any,
     * with the tax inside it per code. A process manager turns it into a
     * CustomerBalance credit; the order itself only remembers that it was raised.
     *
     * @return Option<OrderTotals>
     */
    public function netCredit(): Option
    {
        return Option::from($this->netCredit);
    }

    public function isSettlementSuspended(): bool
    {
        // Derived, not raw: no terminal transition clears the flag, so a cancelled order would
        // otherwise keep reporting a hold that settlement can no longer act on.
        return $this->state->isLive() && $this->settlementSuspended;
    }

    /**
     * @return Option<DeadlineId>
     */
    public function paymentDeadlineId(): Option
    {
        return Option::from($this->paymentDeadlineId);
    }

    /**
     * @return Option<Instant>
     */
    public function paymentDeadlineAt(): Option
    {
        return Option::from($this->paymentDeadlineAt);
    }

    protected function applyOrderDrafted(OrderDrafted $event): void
    {
        $this->state = OrderState::Drafted;
        $this->origin = $event->origin;
        $this->customerId = $event->customerId;
        $this->currency = $event->currency;
    }

    protected function applyOrderLineAdded(OrderLineAdded $event): void
    {
        $this->lines[$event->line->lineId->value] = $event->line;
    }

    /**
     * A credit line joins the document's lines like any other — it prices into
     * the amount due the same way. What makes it distinct is its provenance, which
     * this also folds into {@see $creditedNetByLine} and {@see $creditedTaxByLine}
     * so a later `creditLine()` call is checked against every sibling credit this
     * aggregate has ever recorded against the same original line, not just the one
     * the caller happened to know about (see {@see CreditNotePolicy::reconcileCreditedPosition()}).
     */
    protected function applyOrderCreditLineAdded(OrderCreditLineAdded $event): void
    {
        $this->lines[$event->line->lineId->value] = $event->line;

        $originalLine = $event->credits->line->value;
        $creditedNet = $event->line->netOfTax()->abs();

        $this->creditedNetByLine[$originalLine] = ($this->creditedNetByLine[$originalLine] ?? Money::zero(
            $creditedNet->getCurrency(),
        ))->plus($creditedNet);

        foreach ($event->line->taxLines as $tax) {
            $amount = $tax->amount->abs();

            $this->creditedTaxByLine[$originalLine][$tax->code] = ($this->creditedTaxByLine[$originalLine][$tax->code] ?? Money::zero(
                $amount->getCurrency(),
            ))->plus($amount);
        }
    }

    protected function applyOrderLineCredited(OrderLineCredited $event): void
    {
        $this->reliefs[$event->lineId->value][$event->relievedBy->key()] = $event;
    }

    protected function applyOrderLineRemoved(OrderLineRemoved $event): void
    {
        unset($this->lines[$event->lineId->value]);
    }

    protected function applyOrderLineAdjusted(OrderLineAdjusted $event): void
    {
        $this->lines[$event->line->lineId->value] = $event->line;
    }

    protected function applyOrderDiscountApplied(OrderDiscountApplied $event): void
    {
        $this->discounts[] = $event->discount;
    }

    protected function applyOrderPlaced(OrderPlaced $event): void
    {
        $this->amountDue = $event->totals->amountDue;
        $this->placedAt = $event->placedAt;
        $this->state = OrderState::Placed;
    }

    protected function applyOrderNettedToCredit(OrderNettedToCredit $event): void
    {
        $this->netCredit = $event->credit;
    }

    protected function applyOrderPaymentDeadlineSet(OrderPaymentDeadlineSet $event): void
    {
        $this->paymentDeadlineId = $event->deadlineId;
        $this->paymentDeadlineAt = $event->deadlineAt;
    }

    protected function applyOrderExpired(OrderExpired $event): void
    {
        $this->state = OrderState::Expired;
    }

    protected function applyOrderSettlementSuspended(OrderSettlementSuspended $event): void
    {
        $this->settlementSuspended = true;
    }

    protected function applyOrderSettlementResumed(OrderSettlementResumed $event): void
    {
        $this->settlementSuspended = false;
    }

    protected function applyOrderCancelled(OrderCancelled $event): void
    {
        $this->state = OrderState::Cancelled;
    }

    protected function applyOrderMarkedPartiallyPaid(OrderMarkedPartiallyPaid $event): void
    {
        $this->fund($event->amountAllocated);
        $this->state = OrderState::PartiallyPaid;
    }

    protected function applyOrderMarkedPaid(OrderMarkedPaid $event): void
    {
        $this->fund($event->amountAllocated);
        $this->state = OrderState::Paid;
    }

    /**
     * Folds a new allocation into what the order has been funded and refunded.
     * Called before the state moves, so a reversed refund is told apart from new
     * funding by the refund state the order is leaving.
     */
    private function fund(Money $allocated): void
    {
        if ($this->refunded !== null) {
            $this->refunded = OrderAllocationPolicy::refundedAfterFunding(
                $this->state,
                $this->funded ?? $allocated,
                $this->refunded,
                $allocated,
            );
        }

        $this->funded = $this->refunded === null ? $allocated : $allocated->plus($this->refunded);
    }

    protected function applyOrderMarkedUnpaid(OrderMarkedUnpaid $event): void
    {
        // Back to Placed, not to a state of its own: the frozen amount due is
        // untouched, so the obligation is exactly what it was before funding.
        $this->state = OrderState::Placed;
    }

    protected function applyOrderMarkedPartiallyRefunded(OrderMarkedPartiallyRefunded $event): void
    {
        $this->refunded = $event->amountRefunded;
        $this->state = OrderState::PartiallyRefunded;
    }

    protected function applyOrderMarkedRefunded(OrderMarkedRefunded $event): void
    {
        $this->refunded = $event->amountRefunded;
        $this->state = OrderState::Refunded;
    }

    protected function applyOrderCompleted(OrderCompleted $event): void
    {
        $this->state = OrderState::Completed;
    }
}
