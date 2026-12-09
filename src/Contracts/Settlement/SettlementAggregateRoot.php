<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Option\Option;

/**
 * @extends AggregateRoot<SettlementId>
 */
interface SettlementAggregateRoot extends AggregateRoot
{
    /** The provider whose report this settlement reconciles. */
    public function provider(): Provider;

    /** The gateway payout this report announced. */
    public function payout(): ExternalRef;

    /** The amount the gateway declared it paid out. */
    public function declaredPayout(): Money;

    /** When the payout settled, per the report. */
    public function settledAt(): Instant;

    /**
     * The lines whose reference matched a known Transaction, in report order.
     *
     * @return list<SettlementLine>
     */
    public function matchedLines(): array;

    /**
     * The lines that matched nothing — each also carried by an unmatched-line
     * discrepancy, in report order.
     *
     * @return list<SettlementLine>
     */
    public function unmatchedLines(): array;

    /**
     * The reconciliation state of the report line settling {@see $reference};
     * None when no line in this report references that resource.
     *
     * @return Option<SettlementLineStatus>
     */
    public function lineStatus(ExternalRef $reference): Option;

    /**
     * The fee and payout facts this settlement produced, in recorded order (fees
     * in report order, then the payout).
     *
     * Each matched line's non-zero fee and a non-zero payout are here, whichever
     * way the money ran. A line's fee is a
     * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee} when
     * the gateway kept it and a
     * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal}
     * when it handed it back (a negative `fee`); the payout is a
     * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout},
     * or a {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal}
     * when the gateway pulled money back out of the bank (a negative
     * {@see declaredPayout()}). A {@see Transaction} amount is strictly positive,
     * so a reversal carries the magnitude and its type carries the direction.
     *
     * A zero fee or a zero payout moved no money and produces no fact. Only
     * matched lines produce a fee fact: an unmatched line is a discrepancy, and
     * its fee is preserved on the line it carries.
     *
     * @return list<Transaction>
     */
    public function recordedTransactions(): array;

    /**
     * Every disagreement between the report and the ledger: line-level ones
     * (unmatched, or matched but diverging on amount) in report order, then any
     * payout mismatch, then any ledger Transaction this report left unsettled.
     * Everything wrong WITH the report precedes what is missing FROM it.
     *
     * @return list<SettlementDiscrepancy>
     */
    public function discrepancies(): array;

    /** True when the report reconciled completely — no discrepancy of any kind. */
    public function isReconciled(): bool;
}
