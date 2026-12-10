<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * The command surface of an Order, as your handlers see it after loading one from
 * {@see OrderRepository}. The concrete event-sourced root lives under `Infra`;
 * start a new order with its `draft()` factory.
 *
 * Methods take domain value types rather than the Core command DTOs, because a
 * contract may not depend on Core. Your command handler translates each DTO into
 * the matching call here. Every method guards before it records, so a refused
 * command throws and leaves the order untouched.
 *
 * @extends AggregateRoot<OrderId>
 */
interface OrderAggregateRoot extends AggregateRoot
{
    public function addLine(OrderLine $line): void;

    public function removeLine(LineId $lineId): void;

    public function adjustLine(OrderLine $line): void;

    /**
     * Credits a line an earlier order charged, on a drafted corrective document.
     * You supply the credit's tax, one entry per code, as on any other line; the
     * order refuses tax the position cannot bear.
     *
     * @param list<TaxTotal> $taxes
     * @param non-empty-string $description
     */
    public function creditLine(
        LineId $lineId,
        CreditableLine $position,
        Money $net,
        array $taxes,
        string $description,
    ): void;

    /**
     * Records, on this placed order, that a credit note or a refund relieves part
     * of one of its lines: `$net` of its net and `$taxes` of its tax, each positive.
     *
     * This order is the one record of what has been relieved against each of its
     * lines, so it refuses a relief the line cannot bear by the rules of
     * {@see creditLine()}, counting every relief recorded before it, whatever
     * position the credit note or refund was built from. It also refuses once the
     * order was cancelled or expired. Record it, and persist this order, before you
     * persist the credit note or the refund.
     *
     * `$relievedBy` identifies the relief. The same relief again, with the same
     * figures, records nothing, so a handler that failed after persisting this
     * order can be retried whole; different figures under the same identity throw
     * `InvalidArgumentException`.
     *
     * @param list<TaxTotal> $taxes
     */
    public function recordLineCredit(LineId $lineId, Money $net, array $taxes, RelievingDocument $relievedBy): void;

    /**
     * What one of this placed order's lines still has left to credit: its net and
     * tax as charged, less every relief recorded against it. Build a credit note's
     * credit line, or bound a refund that states tax, from this position.
     *
     * Pass the document you are building as `$before` to leave out the reliefs it
     * already carries: that is the position as it stood before you recorded them,
     * so a retried handler builds the same document again.
     */
    public function creditPosition(LineId $lineId, ?RelievingDocument $before = null): CreditableLine;

    public function applyDiscount(DiscountSnapshot $discount): void;

    public function place(Instant $placedAt): void;

    public function setPaymentDeadline(DeadlineId $deadlineId, Instant $deadlineAt): void;

    public function expire(Instant $expiredAt): void;

    public function suspendSettlement(): void;

    public function resumeSettlement(): void;

    public function cancel(): void;

    public function markPartiallyPaid(Money $amountAllocated): void;

    public function markPaid(Money $amountAllocated): void;

    public function markUnpaid(): void;

    public function markPartiallyRefunded(Money $amountRefunded): void;

    public function markRefunded(Money $amountRefunded): void;

    public function complete(): void;

    public function state(): OrderState;
}
