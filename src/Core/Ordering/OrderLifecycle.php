<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use Psl\Iter;

/**
 * The Order state machine: which state an order may move to from the one it is in.
 *
 * An order becomes paid because funding was allocated to it, not because a
 * gateway said yes, so the funded states are reversible. When an allocation is
 * reversed, the order moves back down the table rather than forward to a
 * terminal state.
 *
 * Refunds are reached only from a fully funded order: `Paid`, or `Completed`
 * once it was fulfilled. Each further partial refund stays `PartiallyRefunded`,
 * and a chargeback of what a partially refunded order still holds takes it back
 * to `PartiallyPaid`. A refund of part of a partially paid order is not a refund
 * state: it takes funding back, so the order stays `PartiallyPaid` or falls back
 * to `Placed`, and the obligation stands until a credit note reduces it. A
 * refund the provider reverses gives its allocation back, so a refunded or
 * partially refunded order follows it to `Paid`, and a refunded one to
 * `PartiallyPaid` if only part returns.
 *
 * The funded states return to `Placed`, which means "a live obligation with
 * nothing allocated against it". There is no separate `Unpaid` state: a second
 * state with that meaning would force every collections read model to treat two
 * values as equivalent. The difference between "never funded" and "funded then
 * fully reversed" lives in the event stream, not in a state field.
 *
 * That reversal is deliberately not an edge in {@see allowedFrom()}. The table is
 * keyed on `(from, to)` alone, with no notion of which command is asking, so a
 * `Paid -> Placed` edge would be open to any caller that wants to reach `Placed`,
 * including {@see OrderPolicy::priceForPlacement()}. That would allow an
 * already-funded order to be placed a second time, double-posting revenue and tax
 * into permanent history with no `billing.order.marked_unpaid` to explain it. The reversal
 * has its own check, {@see self::assertCanReverseAllocation()}, so the shared
 * table stays a forward-only machine.
 */
final class OrderLifecycle
{
    public static function transitionTo(OrderState $from, OrderState $to, string $verb): void
    {
        if (!self::canTransition($from, $to)) {
            throw new DomainException("Cannot {$verb} an order in the {$from->value} state.");
        }
    }

    /**
     * Refuses to mark unpaid an order that is not funded. Only `Paid`,
     * `PartiallyPaid` and `PartiallyRefunded` can fall back to `Placed`: a
     * partially refunded order still holds the funding not given back, which a
     * chargeback can take. The class docblock explains why this is a separate
     * check rather than an edge in {@see allowedFrom()}.
     */
    public static function assertCanReverseAllocation(OrderState $from): void
    {
        if (!Iter\contains([OrderState::Paid, OrderState::PartiallyPaid, OrderState::PartiallyRefunded], $from)) {
            throw new DomainException("Cannot mark unpaid an order in the {$from->value} state.");
        }
    }

    private static function canTransition(OrderState $from, OrderState $to): bool
    {
        return Iter\contains(self::allowedFrom($from), $to);
    }

    /**
     * @return list<OrderState>
     */
    private static function allowedFrom(OrderState $from): array
    {
        return match ($from) {
            OrderState::Drafted => [OrderState::Placed, OrderState::Cancelled],
            OrderState::Placed => [
                OrderState::PartiallyPaid,
                OrderState::Paid,
                OrderState::Cancelled,
                OrderState::Expired,
            ],
            OrderState::PartiallyPaid => [
                OrderState::PartiallyPaid,
                OrderState::Paid,
                OrderState::Expired,
            ],
            OrderState::Paid => [
                OrderState::PartiallyPaid,
                OrderState::PartiallyRefunded,
                OrderState::Refunded,
                OrderState::Completed,
            ],
            // A refund the provider reverses restores the allocation it took, and the order
            // follows its allocation back to paid, or partially paid if only part returns.
            OrderState::PartiallyRefunded => [
                OrderState::PartiallyPaid,
                OrderState::PartiallyRefunded,
                OrderState::Refunded,
                OrderState::Paid,
            ],
            OrderState::Refunded => [OrderState::Paid, OrderState::PartiallyPaid],
            OrderState::Completed => [OrderState::PartiallyRefunded, OrderState::Refunded],
            OrderState::Cancelled, OrderState::Expired => [],
        };
    }
}
