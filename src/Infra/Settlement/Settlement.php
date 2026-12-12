<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementAggregateRoot;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineStatus;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementLineMatched;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliation;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The concrete EventSauce aggregate root for a Settlement, one per ingested
 * gateway payout or settlement report. The whole reconciliation is decided at
 * {@see ingest()} by the pure {@see SettlementReconciliation} policy; this root
 * only records the outcome as facts, in narrative order: report ingested, matched
 * lines, fee facts, payout fact, discrepancies.
 *
 * After ingestion the aggregate is read-only. Its facts are immutable, and its
 * discrepancies are escalated by
 * {@see \JoelButcher\Billing\Core\Process\SettlementReconciliationProcess},
 * never resolved here.
 */
final class Settlement implements SettlementAggregateRoot
{
    /** @use AggregateRootBehaviour<SettlementId> */
    use AggregateRootBehaviour;

    private Provider $provider;

    private ExternalRef $payout;

    private Money $declaredPayout;

    private Instant $settledAt;

    /** @var list<SettlementLine> */
    private array $matchedLines = [];

    /** @var list<SettlementLine> */
    private array $unmatchedLines = [];

    /** @var list<Transaction> */
    private array $transactions = [];

    /** @var list<SettlementDiscrepancy> */
    private array $discrepancies = [];

    /**
     * Reconcile the report against the ledger facts and record the outcome.
     *
     * Reconciliation runs before the aggregate is created, so a refusal leaves no
     * events behind. A report that disagrees with the ledger is not refused: each
     * disagreement is recorded as a discrepancy.
     *
     * @throws \JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType when a known transaction's type
     *         is not one the registry replays as itself, raised by {@see SettlementReconciliation::reconcile()}
     */
    public static function ingest(
        SettlementId $settlementId,
        SettlementReport $report,
        IdGenerator $ids,
        ReconciliationFacts $facts,
    ): self {
        $result = SettlementReconciliation::reconcile($settlementId, $report, $ids, $facts);

        $settlement = new self($settlementId);
        $settlement->recordThat(new SettlementReportIngested($report));

        foreach ($result->matched as $line) {
            $settlement->recordThat(new SettlementLineMatched($line));
        }

        foreach ($result->fees as $fee) {
            $settlement->recordThat(new SettlementFeeRecorded($fee));
        }

        $result->payout->inspect(static fn(Transaction $payout) => $settlement->recordThat(
            new SettlementPayoutRecorded($payout),
        ));

        foreach ($result->discrepancies as $discrepancy) {
            $settlement->recordThat(new SettlementDiscrepancyDetected($discrepancy));
        }

        return $settlement;
    }

    public function provider(): Provider
    {
        return $this->provider;
    }

    public function payout(): ExternalRef
    {
        return $this->payout;
    }

    public function declaredPayout(): Money
    {
        return $this->declaredPayout;
    }

    public function settledAt(): Instant
    {
        return $this->settledAt;
    }

    public function matchedLines(): array
    {
        return $this->matchedLines;
    }

    public function unmatchedLines(): array
    {
        return $this->unmatchedLines;
    }

    public function lineStatus(ExternalRef $reference): Option
    {
        if (self::settlesReference($this->matchedLines, $reference)) {
            return Some(SettlementLineStatus::Matched);
        }

        if (self::settlesReference($this->unmatchedLines, $reference)) {
            return Some(SettlementLineStatus::Unmatched);
        }

        return None();
    }

    public function recordedTransactions(): array
    {
        return $this->transactions;
    }

    public function discrepancies(): array
    {
        return $this->discrepancies;
    }

    public function isReconciled(): bool
    {
        return $this->discrepancies === [];
    }

    /**
     * @param list<SettlementLine> $lines
     */
    private static function settlesReference(array $lines, ExternalRef $reference): bool
    {
        return Iter\any($lines, static fn(SettlementLine $line): bool => $line->reference->equals($reference));
    }

    protected function applySettlementReportIngested(SettlementReportIngested $event): void
    {
        $this->provider = $event->report->provider;
        $this->payout = $event->report->payout;
        $this->declaredPayout = $event->report->declaredPayout;
        $this->settledAt = $event->report->settledAt;
    }

    protected function applySettlementLineMatched(SettlementLineMatched $event): void
    {
        $this->matchedLines[] = $event->line;
    }

    protected function applySettlementFeeRecorded(SettlementFeeRecorded $event): void
    {
        $this->transactions[] = $event->transaction;
    }

    protected function applySettlementPayoutRecorded(SettlementPayoutRecorded $event): void
    {
        $this->transactions[] = $event->transaction;
    }

    protected function applySettlementDiscrepancyDetected(SettlementDiscrepancyDetected $event): void
    {
        $this->discrepancies[] = $event->discrepancy;

        // Only an unmatched-line discrepancy contributes to unmatchedLines(). An
        // amount mismatch carries a line too, but that line matched a real ledger
        // Transaction — filing it here would report it as both matched and
        // unmatched, and lineStatus() would then answer with whichever list it
        // happened to read first.
        if ($event->discrepancy->kind !== SettlementDiscrepancyKind::UnmatchedLine) {
            return;
        }

        $event->discrepancy->line->inspect(function (SettlementLine $line): void {
            $this->unmatchedLines[] = $line;
        });
    }
}
