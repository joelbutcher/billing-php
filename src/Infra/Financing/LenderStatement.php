<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Financing\LenderStatementAggregateRoot;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;
use JoelButcher\Billing\Core\Financing\LenderStatementReconciliation;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The concrete EventSauce aggregate root for a LenderStatement, one per ingested
 * lender statement. The whole reconciliation is decided at {@see ingest()} by the
 * pure {@see LenderStatementReconciliation} policy; this root only records the
 * outcome as facts, in narrative order: statement ingested, matched lines,
 * discrepancies, then the net (or the fact that it netted to zero).
 *
 * After ingestion the aggregate is read-only, and so are its discrepancies: they
 * describe the statement against the facts known when it was taken in. A fact
 * recorded later, such as an advance the statement reached first, does not clear an
 * `unmatched_line`, and {@see isReconciled()} stays false. The consumer reconciles
 * that in its own discrepancy workflow, not by checking the statement again.
 *
 * Booking a statement once is the event store's job, not this root's: the consumer
 * derives the id from the lender and the statement reference, so a second ingest of
 * the same statement writes to a stream that already exists and fails its version
 * check.
 */
final class LenderStatement implements LenderStatementAggregateRoot
{
    /** @use AggregateRootBehaviour<LenderStatementId> */
    use AggregateRootBehaviour;

    private Provider $lender;

    private string $reference;

    private Money $net;

    private Instant $issuedAt;

    /** @var list<LenderStatementLine> */
    private array $matchedLines = [];

    /** @var list<LenderStatementDiscrepancy> */
    private array $discrepancies = [];

    /** @var Option<Transaction> */
    private Option $recordedTransaction;

    private bool $nettedToZero = false;

    /**
     * Reconcile the statement against the known lender facts and record the outcome.
     *
     * Reconciliation runs before the aggregate is created, so a refusal leaves no
     * events behind and nothing can throw once the first event is recorded. A
     * statement that disagrees with the ledger is not refused: each disagreement is
     * recorded as a discrepancy.
     *
     * @throws \InvalidArgumentException when a known transaction belongs to another lender, is in another
     *         currency, is not a lender advance fact or is handed in twice, raised by
     *         {@see LenderStatementReconciliation::reconcile()}
     */
    public static function ingest(IngestLenderStatement $command): self
    {
        $result = LenderStatementReconciliation::reconcile(
            $command->statementId,
            $command->report,
            $command->netTransactionId,
            $command->facts,
        );

        $statement = new self($command->statementId);
        $statement->recordThat(new LenderStatementIngested($command->report));

        foreach ($result->matched as $line) {
            $statement->recordThat(new LenderStatementLineMatched($line));
        }

        foreach ($result->discrepancies as $discrepancy) {
            $statement->recordThat(new LenderStatementDiscrepancyDetected($discrepancy));
        }

        $statement->recordThat($result->net->mapOrElse(
            static fn(): LenderStatementNettedToZero => new LenderStatementNettedToZero(),
            static fn(Transaction $net): LenderStatementNetRecorded => new LenderStatementNetRecorded($net),
        ));

        return $statement;
    }

    public function lender(): Provider
    {
        return $this->lender;
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function net(): Money
    {
        return $this->net;
    }

    public function issuedAt(): Instant
    {
        return $this->issuedAt;
    }

    public function matchedLines(): array
    {
        return $this->matchedLines;
    }

    public function discrepancies(): array
    {
        return $this->discrepancies;
    }

    public function isReconciled(): bool
    {
        return $this->discrepancies === [];
    }

    public function recordedTransaction(): Option
    {
        return $this->recordedTransaction ?? None();
    }

    public function nettedToZero(): bool
    {
        return $this->nettedToZero;
    }

    protected function applyLenderStatementIngested(LenderStatementIngested $event): void
    {
        $this->lender = $event->report->lender;
        $this->reference = $event->report->reference;
        $this->net = $event->report->net;
        $this->issuedAt = $event->report->issuedAt;
    }

    protected function applyLenderStatementLineMatched(LenderStatementLineMatched $event): void
    {
        $this->matchedLines[] = $event->line;
    }

    protected function applyLenderStatementDiscrepancyDetected(LenderStatementDiscrepancyDetected $event): void
    {
        $this->discrepancies[] = $event->discrepancy;
    }

    protected function applyLenderStatementNetRecorded(LenderStatementNetRecorded $event): void
    {
        $this->recordedTransaction = Some($event->transaction);
    }

    protected function applyLenderStatementNettedToZero(LenderStatementNettedToZero $event): void
    {
        $this->nettedToZero = true;
    }
}
