<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use Psl\Iter;
use Psl\Vec;

/**
 * The ledger-side facts one reconciliation run is handed.
 *
 * Reconciliation is a pure function: it queries nothing, reads no clock and
 * resolves no projection. Everything it needs to know about the ledger arrives
 * here, resolved by the message-aware handler before the domain is invoked.
 */
final readonly class ReconciliationFacts
{
    /**
     * @param list<Transaction> $known
     * @param list<Transaction> $outstanding
     */
    private function __construct(
        public array $known,
        public array $outstanding,
    ) {}

    /**
     * The Transaction facts the ledger accounts for, against which report lines are
     * matched. An empty set is legitimate: every line then raises an unmatched-line
     * discrepancy.
     */
    public static function of(Transaction ...$known): self
    {
        return new self(Vec\values($known), []);
    }

    /**
     * The Transactions the ledger is still carrying unsettled, and has been carrying
     * long enough that the consumer wants them chased. Any of them this report does
     * not settle raises an unsettled-transaction discrepancy — the ledger → report
     * direction of reconciliation, and the control that catches a gateway quietly
     * withholding funds.
     *
     * What counts as too long is not decided here. The core reads no clock and
     * holds no ageing threshold; only the consumer's projection knows which charges
     * every prior report has already settled and how old is too old. It hands in the
     * conclusion, and the reconciliation run puts it in the audit trail with
     * everything this report failed to account for.
     *
     * Each must also be a known Transaction. One that is not would be chased and
     * unmatched at once — a report line settling it would raise "matches nothing"
     * while the ageing check called it settled — so the pair of projections
     * disagreeing is a wiring error, not a discrepancy to record.
     *
     * **Each call replaces the outstanding set rather than adding to it.** The
     * returned set carries only the transactions passed to that call, so pass every
     * outstanding transaction in one call:
     *
     * ```php
     * $facts = ReconciliationFacts::of(...$known)->outstanding(...$overdue);
     * ```
     */
    public function outstanding(Transaction ...$outstanding): self
    {
        foreach ($outstanding as $transaction) {
            $accounted = Iter\any($this->known, static fn(Transaction $known): bool => $known->equals($transaction));

            if (!$accounted) {
                throw new InvalidArgumentException('An outstanding transaction must also be a known transaction.');
            }
        }

        return new self($this->known, Vec\values($outstanding));
    }
}
