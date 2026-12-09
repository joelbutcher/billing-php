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
