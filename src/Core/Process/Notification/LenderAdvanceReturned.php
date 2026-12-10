<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Money went back to the lender out of an advance (a clawback or a refund to the
 * lender), and the allocation it paid has been reversed and acknowledged, so the orders it
 * names are no longer paid for by that much. Raised by
 * {@see \JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess} so you can act on the
 * business consequence: recompute paid state, ask the customer for another way to pay, or
 * cancel what the order was for.
 *
 * It is raised only once those reversals have landed, and it names only the orders that
 * acknowledged one, because tearing down a service for an order whose reversal never landed
 * would be the worse error.
 *
 * {@see $kind} says what the return means for the orders. After a clawback the sale stands,
 * so recompute paid state: the customer still owes what the lender took back. After a refund
 * to the lender the sale was undone, so add what was reversed on each order to its refunded
 * total, as you do for a settled refund.
 *
 * When the lender takes back more than the advance still has allocated, {@see $reversed} is
 * less than {@see $returned} and {@see self::shortfall()} is the difference. With nothing
 * allocated at all it is raised at once, naming no orders.
 */
final readonly class LenderAdvanceReturned
{
    /**
     * @param TransactionId $transaction the return's own ledger fact, which tells one return
     *                                   on an advance from another
     * @param list<OrderId> $orders the orders whose Allocation streams confirmed a reversal
     * @param Money $returned what the lender took back
     * @param Money $reversed what was still allocated and has been reversed
     * @param AdvanceReturnKind $kind a clawback, or a refund to the lender
     */
    public function __construct(
        public LenderAdvanceId $advance,
        public TransactionId $transaction,
        public array $orders,
        public Money $returned,
        public Money $reversed,
        public Instant $returnedAt,
        public AdvanceReturnKind $kind,
    ) {}

    /** The part of the return that no allocation could absorb. */
    public function shortfall(): Money
    {
        return $this->returned->minus($this->reversed);
    }
}
