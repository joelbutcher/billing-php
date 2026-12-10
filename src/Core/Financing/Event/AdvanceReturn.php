<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Collection\VectorInterface;

/**
 * Money going back to the lender out of an advance: a clawback or a refund
 * to the lender. Each one takes back that much of what the advance paid towards its
 * orders, and each carries those orders, so whatever reverses the allocation needs
 * nothing remembered from the advance itself.
 */
interface AdvanceReturn
{
    /** The ledger fact this return is recorded as, which identifies it among the advance's returns. */
    public function transaction(): TransactionId;

    /** What goes back to the lender, gross. */
    public function returned(): Money;

    /**
     * The orders the advance paid for, in the priority it paid them.
     *
     * @return VectorInterface<OrderId>
     */
    public function orders(): VectorInterface;

    public function returnedAt(): Instant;

    /** Whether the lender clawed the money back or the sale was undone. */
    public function kind(): AdvanceReturnKind;
}
