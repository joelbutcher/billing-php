<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Option\Option;

/**
 * @extends AggregateRoot<LenderStatementId>
 */
interface LenderStatementAggregateRoot extends AggregateRoot
{
    /** The lender whose statement this is. */
    public function lender(): Provider;

    /** The lender's own reference for the statement. */
    public function reference(): string;

    /** The signed net the lender stated: positive when the lender pays the business. */
    public function net(): Money;

    /** When the lender issued the statement. */
    public function issuedAt(): Instant;

    /**
     * The lines whose figure agrees with the known facts under their reference, in
     * statement order. A line whose figure differs is an amount mismatch, not matched.
     *
     * @return list<LenderStatementLine>
     */
    public function matchedLines(): array;

    /**
     * Every disagreement between the statement and the ledger: line-level ones in
     * statement order, then any net mismatch.
     *
     * @return list<LenderStatementDiscrepancy>
     */
    public function discrepancies(): array;

    /**
     * True when the statement reconciled completely, with no discrepancy of any kind.
     * Decided once, against the facts handed in at ingest: a fact recorded later does
     * not change it.
     */
    public function isReconciled(): bool;

    /**
     * The ledger fact this statement produced, if any.
     *
     * @return Option<Transaction>
     */
    public function recordedTransaction(): Option;

    /** True when the statement netted to zero, so it moved no money and records no fact. */
    public function nettedToZero(): bool;
}
