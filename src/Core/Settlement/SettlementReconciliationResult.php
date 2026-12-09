<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement;

use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use Superscript\Monads\Option\Option;

/**
 * The complete outcome of reconciling one settlement report: which lines matched
 * known Transactions, the fee and payout {@see Transaction} facts to record, and
 * every discrepancy detected. The invariant "each report line is either matched
 * or raises a discrepancy — never silently dropped" is visible here: a line
 * absent from {@see $matched} appears inside an unmatched-line discrepancy. A
 * matched line may raise one too, when it diverges from the ledger on amount.
 */
final readonly class SettlementReconciliationResult
{
    /**
     * @param list<SettlementLine> $matched lines whose charge matched a known Transaction, in report order
     * @param list<Transaction> $fees one fact per matched line with a non-zero fee, in report order: a Fee for a fee kept, a FeeReversal for one handed back
     * @param Option<Transaction> $payout the declared payout as a Payout fact, or as a PayoutReversal of the magnitude when it is negative; None only when it is zero
     * @param list<SettlementDiscrepancy> $discrepancies line-level ones in report order, then any payout mismatch, then any unsettled ledger Transaction
     */
    public function __construct(
        public array $matched,
        public array $fees,
        public Option $payout,
        public array $discrepancies,
    ) {}

    /** True when the report agreed with the ledger completely. */
    public function isReconciled(): bool
    {
        return $this->discrepancies === [];
    }
}
