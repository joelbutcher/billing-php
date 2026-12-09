<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;

/**
 * Records that `$lender` paid `$amount` for the orders in `$orderIds`, under its own
 * reference `$advance`, as the `lender_advance` transaction `$transactionId`. It opens
 * the advance: handle it with `LenderAdvance::fund()`.
 *
 * List the orders in the priority the advance should pay them: each is offered what it
 * still owes in turn, and the last takes whatever remains.
 */
final readonly class FundLenderAdvance
{
    /**
     * A copy taken on construction rather than the caller's vector, so the orders the
     * advance was checked against are the orders it records.
     *
     * @var VectorInterface<OrderId>
     */
    public VectorInterface $orderIds;

    /**
     * @param VectorInterface<OrderId> $orderIds
     */
    public function __construct(
        public LenderAdvanceId $advanceId,
        public Provider $lender,
        VectorInterface $orderIds,
        public Money $amount,
        public ExternalRef $advance,
        public TransactionId $transactionId,
        public Instant $fundedAt,
    ) {
        $this->orderIds = new Vector($orderIds->toArray());
    }
}
