<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Records that `$gross` of what an advance paid for was undone and goes back to the
 * lender, under its reference `$refund`, as the `refund_to_lender` transaction
 * `$transactionId`. `$taxes` is the tax inside `$gross`, one entry per code, as you
 * state it. Handle it with `LenderAdvance::refundToLender()`.
 */
final readonly class RefundAdvanceToLender
{
    /**
     * @param list<TaxTotal> $taxes
     */
    public function __construct(
        public LenderAdvanceId $advanceId,
        public TransactionId $transactionId,
        public Money $gross,
        public array $taxes,
        public ExternalRef $refund,
        public Instant $refundedAt,
    ) {}
}
