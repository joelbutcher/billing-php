<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Financing\LenderAdvancePolicy;

/**
 * Records that the lender ended the agreement early and took back `$taken` under its reference
 * `$ending`: `$undone` of it undoes the sale, with `$undoneTaxes` inside it, and `$owedAgain`
 * is owed again by the customer. Handle it with `LenderAdvance::endEarly()`.
 *
 * The lender states all three figures, so they are all carried here, and this is where they
 * are checked against each other: parts that do not add up to the lender's figure are refused
 * when the command is made. The aggregate takes only `$taken` and `$undone`, so the parts can
 * never disagree inside it.
 *
 * `$refundTransactionId` names the `refund_to_lender` transaction of the undone part and
 * `$clawbackTransactionId` the `advance_clawback` of the part owed again. A part that is zero
 * produces no transaction, but both ids are always given.
 */
final readonly class EndLenderAdvanceEarly
{
    /**
     * @param list<TaxTotal> $undoneTaxes the tax inside `$undone`, one entry per code
     *
     * @throws \DomainException when the parts do not add up to `$taken`, one is negative, or both
     *                          transaction ids are the same
     */
    public function __construct(
        public LenderAdvanceId $advanceId,
        public TransactionId $refundTransactionId,
        public TransactionId $clawbackTransactionId,
        public Money $taken,
        public Money $undone,
        public Money $owedAgain,
        public array $undoneTaxes,
        public ExternalRef $ending,
        public EndingReason $reason,
        public Instant $endedAt,
    ) {
        LenderAdvancePolicy::assertDistinctTransactions($refundTransactionId, $clawbackTransactionId);
        LenderAdvancePolicy::assertEarlyEnding($taken, $undone, $owedAgain);
    }
}
