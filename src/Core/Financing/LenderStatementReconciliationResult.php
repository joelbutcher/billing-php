<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use Superscript\Monads\Option\Option;

/**
 * The complete outcome of reconciling one lender statement: which lines matched
 * recorded facts, every discrepancy found, and the net {@see Transaction} to book.
 *
 * Every line is in exactly one place: {@see $matched}, an unmatched-line discrepancy
 * or an amount-mismatch discrepancy, so none is silently dropped and a line whose
 * figure differs never passes as matched. The net is there whatever the discrepancies
 * say, because that money moved; it is none only when the statement netted to exactly zero.
 */
final readonly class LenderStatementReconciliationResult
{
    /**
     * @param list<LenderStatementLine> $matched lines whose figure equals the known facts' sum under their reference, in report order
     * @param list<LenderStatementDiscrepancy> $discrepancies line-level ones in report order, then any net mismatch
     * @param Option<Transaction> $net the declared net as a lender settlement or payment; None only when it is zero
     */
    public function __construct(
        public array $matched,
        public array $discrepancies,
        public Option $net,
    ) {}

    /** True when the statement agreed with the recorded facts completely. */
    public function isReconciled(): bool
    {
        return $this->discrepancies === [];
    }
}
