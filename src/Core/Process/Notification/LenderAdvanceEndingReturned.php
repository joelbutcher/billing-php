<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * The lender ended the agreement early and took back {@see $returned} in one figure, and the
 * allocation the advance paid has been reversed and acknowledged. Raised by
 * {@see \JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess} in place of
 * {@see LenderAdvanceReturned} for an early ending, because one return here means two things
 * for the orders and you need both figures to act on it.
 *
 * {@see $undone} of it undid the sale: add it to the orders' refunded totals, as for a refund
 * to the lender. {@see $owedAgain} is owed again by the customer: recompute paid state and
 * decide how to collect it, as after a clawback. The two always add up to {@see $returned}.
 *
 * Like {@see LenderAdvanceReturned}, it is raised only once the reversals have landed, it names
 * only the orders that acknowledged one, and when the lender takes back more than the advance
 * still has allocated, {@see self::shortfall()} is the difference.
 */
final readonly class LenderAdvanceEndingReturned
{
    /**
     * @param TransactionId $transaction the ending's identity among the advance's returns: its
     *                                   refund transaction, even when nothing was undone
     * @param list<OrderId> $orders the orders whose Allocation streams confirmed a reversal
     * @param Money $returned what the lender took back, both parts together
     * @param Money $undone the part that undid the sale
     * @param Money $owedAgain the part the customer owes again
     * @param Money $reversed what was still allocated and has been reversed
     * @param EndingReason $reason why the agreement ended, as you stated it
     */
    public function __construct(
        public LenderAdvanceId $advance,
        public TransactionId $transaction,
        public array $orders,
        public Money $returned,
        public Money $undone,
        public Money $owedAgain,
        public Money $reversed,
        public Instant $returnedAt,
        public EndingReason $reason,
    ) {}

    /** The part of the ending that no allocation could absorb. */
    public function shortfall(): Money
    {
        return $this->returned->minus($this->reversed);
    }
}
