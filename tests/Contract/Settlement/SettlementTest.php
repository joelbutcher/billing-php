<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementAggregateRoot;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineStatus;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementLineMatched;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversNothing]
final class SettlementTest extends TestCase
{
    private const int SETTLED_AT = 1_750_000_000;

    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function charge(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private function payoutRef(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'payout', $id);
    }

    /** The ledger fact a report line is matched against. */
    private function ledgerCharge(string $id, string $amount): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $id),
            new Charge(),
            $this->gbp($amount),
            $this->charge($id),
            new Provenance(ProvenanceType::Payment, 'pay-' . $id),
            Instant::of(self::SETTLED_AT),
        );
    }

    private function line(string $charge, string $gross, string $fee): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            $this->charge($charge),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    private function report(string $payout, string $declared, SettlementLine ...$lines): SettlementReport
    {
        return new SettlementReport(
            Provider::fromString('stripe'),
            $this->payoutRef($payout),
            $this->gbp($declared),
            Instant::of(self::SETTLED_AT),
            ...$lines,
        );
    }

    private function ingest(SettlementReport $report, Transaction ...$known): Settlement
    {
        return Settlement::ingest(
            SettlementId::fromString('settle-1'),
            $report,
            new SequentialIdGenerator(),
            ReconciliationFacts::of(...$known),
        );
    }

    /**
     * @param iterable<object> $events
     *
     * @return list<class-string>
     */
    private function classesOf(iterable $events): array
    {
        return Vec\map(Vec\values($events), static fn(object $event): string => $event::class);
    }

    // --- Staged acceptance scenario 1: clean payout report ------------------

    #[Test]
    public function aCleanPayoutReportMatchesAndRecordsFeePlusPayout(): void
    {
        $settlement = $this->ingest(
            $this->report('po_1', '97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertTrue(
            $settlement
                ->lineStatus($this->charge('ch_1'))
                ->isSomeAnd(static fn(SettlementLineStatus $status): bool => $status === SettlementLineStatus::Matched),
        );
        self::assertCount(1, $settlement->matchedLines());
        self::assertSame([], $settlement->unmatchedLines());

        $transactions = $settlement->recordedTransactions();
        self::assertCount(2, $transactions);
        self::assertInstanceOf(Fee::class, $transactions[0]->type);
        self::assertTrue($transactions[0]->money->isEqualTo($this->gbp('3.00')));
        self::assertInstanceOf(Payout::class, $transactions[1]->type);
        self::assertTrue($transactions[1]->money->isEqualTo($this->gbp('97.00')));
        self::assertSame(ProvenanceType::Settlement, $transactions[0]->provenance->type);
        self::assertSame('settle-1', $transactions[0]->provenance->reference);

        self::assertSame([], $settlement->discrepancies());
        self::assertTrue($settlement->isReconciled());
    }

    #[Test]
    public function aCleanIngestRecordsTheFactsInNarrativeOrder(): void
    {
        $settlement = $this->ingest(
            $this->report('po_1', '97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertSame(
            [
                SettlementReportIngested::class,
                SettlementLineMatched::class,
                SettlementFeeRecorded::class,
                SettlementPayoutRecorded::class,
            ],
            $this->classesOf($settlement->releaseEvents()),
        );
    }

    // --- Staged acceptance scenario 2: unmatched line ------------------------

    #[Test]
    public function anUnmatchedLineRaisesADiscrepancyCarryingTheFullLine(): void
    {
        $settlement = $this->ingest($this->report('po_2', '50.00', $this->line('ch_unknown', '50.00', '0.00')));

        self::assertTrue(
            $settlement
                ->lineStatus($this->charge('ch_unknown'))
                ->isSomeAnd(
                    static fn(SettlementLineStatus $status): bool => $status === SettlementLineStatus::Unmatched,
                ),
        );
        self::assertSame([], $settlement->matchedLines());
        self::assertCount(1, $settlement->unmatchedLines());
        self::assertTrue($settlement->unmatchedLines()[0]->equals($this->line('ch_unknown', '50.00', '0.00')));

        self::assertFalse($settlement->isReconciled());
        self::assertCount(1, $settlement->discrepancies());
        self::assertTrue($settlement->discrepancies()[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_unknown',
            '50.00',
            '0.00',
        ))));
    }

    #[Test]
    public function aLineDisagreeingWithTheLedgerAmountIsMatchedAndAlsoRaisesADiscrepancy(): void
    {
        $ledger = $this->ledgerCharge('ch_1', '100.00');

        $settlement = $this->ingest($this->report('po_4', '96.99', $this->line('ch_1', '99.99', '3.00')), $ledger);

        self::assertTrue(
            $settlement
                ->lineStatus($this->charge('ch_1'))
                ->isSomeAnd(static fn(SettlementLineStatus $status): bool => $status === SettlementLineStatus::Matched),
        );
        self::assertCount(1, $settlement->matchedLines());
        self::assertSame([], $settlement->unmatchedLines());

        self::assertFalse($settlement->isReconciled());
        self::assertCount(1, $settlement->discrepancies());
        self::assertTrue($settlement->discrepancies()[0]->equals(SettlementDiscrepancy::amountMismatch(
            $this->line('ch_1', '99.99', '3.00'),
            $ledger,
        )));

        // Fee and payout still recorded: the money moved regardless of the disagreement.
        self::assertCount(2, $settlement->recordedTransactions());
    }

    // --- Staged acceptance scenario 3: net disagrees with lines --------------

    #[Test]
    public function aDeclaredPayoutDisagreeingWithTheLinesRaisesAMismatchDiscrepancy(): void
    {
        $settlement = $this->ingest(
            $this->report('po_3', '90.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertFalse($settlement->isReconciled());
        self::assertCount(1, $settlement->discrepancies());
        self::assertTrue($settlement->discrepancies()[0]->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('90.00'),
            $this->gbp('97.00'),
        )));

        // The declared payout is still recorded — it is the money that reached the bank.
        $transactions = $settlement->recordedTransactions();
        self::assertCount(2, $transactions);
        self::assertInstanceOf(Payout::class, $transactions[1]->type);
        self::assertTrue($transactions[1]->money->isEqualTo($this->gbp('90.00')));
    }

    // --- Refusals ---------------------------------------------------------------

    #[Test]
    public function aKnownTransactionOfAnUnregisteredTypeIsRefusedBeforeTheSettlementExists(): void
    {
        // The line disagrees with the ledger on amount, so without the guard this transaction would
        // be recorded verbatim in `billing.settlement.discrepancy_detected` and only fail when serialized.
        $foreign = new Transaction(
            TransactionId::fromString('txn-ch_1'),
            new RegistryOnlyType('transfer'),
            $this->gbp('100.00'),
            $this->charge('ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay-ch_1'),
            Instant::of(self::SETTLED_AT),
        );

        AggregateScenario::for(
            Settlement::class,
            SettlementId::fromString('settle-1'),
        )->whenCreating(fn(): Settlement => $this->ingest(
            $this->report('po_1', '90.00', $this->line('ch_1', '93.00', '3.00')),
            $foreign,
        ))->thenFailsWith(UnsupportedTransactionType::class, 'its wire name "transfer" is not registered');
    }

    // --- Aggregate contract ---------------------------------------------------

    #[Test]
    public function itExposesTheIngestedReportIdentity(): void
    {
        $settlement = $this->ingest(
            $this->report('po_1', '97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertInstanceOf(SettlementAggregateRoot::class, $settlement);
        self::assertTrue($settlement->aggregateRootId()->equals(SettlementId::fromString('settle-1')));
        self::assertTrue($settlement->provider()->equals(Provider::fromString('stripe')));
        self::assertTrue($settlement->payout()->equals($this->payoutRef('po_1')));
        self::assertTrue($settlement->declaredPayout()->isEqualTo($this->gbp('97.00')));
        self::assertTrue($settlement->settledAt()->isEqualTo(Instant::of(self::SETTLED_AT)));
    }

    #[Test]
    public function aChargeAbsentFromTheReportHasNoLineStatus(): void
    {
        $settlement = $this->ingest(
            $this->report('po_1', '97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertTrue($settlement->lineStatus($this->charge('ch_elsewhere'))->isNone());
    }

    #[Test]
    public function aMixedReportRecordsMatchesFeesPayoutThenDiscrepancies(): void
    {
        $settlement = $this->ingest(
            $this->report(
                'po_1',
                '90.00',
                $this->line('ch_1', '100.00', '3.00'),
                $this->line('ch_unknown', '50.00', '5.50'),
            ),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertSame(
            [
                SettlementReportIngested::class,
                SettlementLineMatched::class,
                SettlementFeeRecorded::class,
                SettlementPayoutRecorded::class,
                SettlementDiscrepancyDetected::class,
                SettlementDiscrepancyDetected::class,
            ],
            $this->classesOf($settlement->releaseEvents()),
        );

        // Unmatched line first (report order), then the payout mismatch.
        self::assertTrue($settlement->discrepancies()[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_unknown',
            '50.00',
            '5.50',
        ))));
        self::assertTrue($settlement->discrepancies()[1]->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('90.00'),
            $this->gbp('141.50'),
        )));
    }

    #[Test]
    public function aPeriodWhoseRefundsOutweighItsSalesIngestsAndReconciles(): void
    {
        $refundRef = new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1');
        $refundLine = new SettlementLine(
            SettlementLineType::Refund,
            $refundRef,
            $this->gbp('-50.00'),
            $this->gbp('-1.50'),
        );
        $ledgerRefund = new Transaction(
            TransactionId::fromString('txn-re_1'),
            new Refund(),
            $this->gbp('50.00'),
            $refundRef,
            new Provenance(ProvenanceType::Refund, 'refund-1'),
            Instant::of(self::SETTLED_AT),
        );

        $settlement = $this->ingest($this->report('po_5', '-48.50', $refundLine), $ledgerRefund);

        self::assertTrue($settlement->declaredPayout()->isEqualTo($this->gbp('-48.50')));
        self::assertCount(1, $settlement->matchedLines());
        self::assertTrue($settlement->isReconciled());

        // The returned fee and the money pulled back from the bank are both real
        // movements, recorded as the magnitude under the type that runs them back.
        self::assertSame(
            [
                SettlementReportIngested::class,
                SettlementLineMatched::class,
                SettlementFeeRecorded::class,
                SettlementPayoutRecorded::class,
            ],
            $this->classesOf($settlement->releaseEvents()),
        );

        $transactions = $settlement->recordedTransactions();
        self::assertCount(2, $transactions);
        self::assertInstanceOf(FeeReversal::class, $transactions[0]->type);
        self::assertTrue($transactions[0]->money->isEqualTo($this->gbp('1.50')));
        self::assertTrue($transactions[0]->externalRef->equals($refundRef));
        self::assertInstanceOf(PayoutReversal::class, $transactions[1]->type);
        self::assertTrue($transactions[1]->money->isEqualTo($this->gbp('48.50')));
        self::assertTrue($transactions[1]->externalRef->equals($this->payoutRef('po_5')));
    }

    #[Test]
    public function aNegativePayoutPeriodPostedInFullLeavesNothingInTheGatewaysClearing(): void
    {
        // The proof the reversed types post the right way round: the gateway's
        // clearing account takes the refund out, and the returned fee and the money
        // pulled back from the bank must put exactly that back. Either type posted
        // forwards would leave clearing short by twice its amount.
        $refundRef = new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1');
        $ledgerRefund = new Transaction(
            TransactionId::fromString('txn-re_1'),
            new Refund(),
            $this->gbp('50.00'),
            $refundRef,
            new Provenance(ProvenanceType::Refund, 'refund-1'),
            Instant::of(self::SETTLED_AT),
        );
        $settlement = $this->ingest(
            $this->report(
                'po_5',
                '-48.50',
                new SettlementLine(SettlementLineType::Refund, $refundRef, $this->gbp('-50.00'), $this->gbp('-1.50')),
            ),
            $ledgerRefund,
        );

        $policy = new DefaultPostingPolicy(new SingleBank('acme_bank_gbp'));
        $chart = new DefaultChartOfAccounts();

        /** @var array<string, Money> $net debits minus credits, per account */
        $net = [];

        foreach ([$ledgerRefund, ...$settlement->recordedTransactions()] as $transaction) {
            foreach ($policy->post($transaction, $chart)->lines as $line) {
                $signed = $line->side === JournalSide::Debit ? $line->amount : $line->amount->negated();
                $net[$line->account->code] = ($net[$line->account->code] ?? $this->gbp('0.00'))->plus($signed);
            }
        }

        self::assertTrue($net['gateway_clearing:stripe']->isZero());
        self::assertTrue($net['refunds']->isEqualTo($this->gbp('50.00')));
        self::assertTrue($net['gateway_fees:stripe']->isEqualTo($this->gbp('-1.50')));
        self::assertTrue($net['bank:acme_bank_gbp']->isEqualTo($this->gbp('-48.50')));
    }

    #[Test]
    public function aChargeTheLedgerIsStillCarryingIsRaisedAsItsOwnFact(): void
    {
        $overdue = $this->ledgerCharge('ch_old', '75.00');

        $settlement = Settlement::ingest(
            SettlementId::fromString('settle-1'),
            $this->report('po_6', '97.00', $this->line('ch_1', '100.00', '3.00')),
            new SequentialIdGenerator(),
            ReconciliationFacts::of($this->ledgerCharge('ch_1', '100.00'), $overdue)->outstanding($overdue),
        );

        self::assertFalse($settlement->isReconciled());
        self::assertCount(1, $settlement->discrepancies());
        self::assertTrue($settlement->discrepancies()[0]->equals(SettlementDiscrepancy::unsettledTransaction(
            $overdue,
        )));

        // It is not a line of this report, so it belongs to neither line list, and
        // the report's own line still reads as matched.
        self::assertCount(1, $settlement->matchedLines());
        self::assertSame([], $settlement->unmatchedLines());
        self::assertTrue($settlement->lineStatus($this->charge('ch_old'))->isNone());
    }

    #[Test]
    public function aZeroDeclaredPayoutRecordsNoPayoutTransaction(): void
    {
        $settlement = $this->ingest(
            $this->report('po_1', '0.00', $this->line('ch_1', '3.00', '3.00')),
            $this->ledgerCharge('ch_1', '3.00'),
        );

        self::assertSame(
            [],
            Vec\filter(
                $settlement->recordedTransactions(),
                static fn($transaction): bool => $transaction->type instanceof Payout,
            ),
        );
        self::assertTrue($settlement->isReconciled());
    }

    #[Test]
    public function aSettlementReconstitutesFromItsPersistedStream(): void
    {
        $messageRepository = new InMemoryMessageRepository();

        /** @var EventSourcedAggregateRootRepository<Settlement> $repository */
        $repository = new EventSourcedAggregateRootRepository(Settlement::class, $messageRepository);

        $settlement = $this->ingest(
            $this->report(
                'po_1',
                '90.00',
                $this->line('ch_1', '100.00', '3.00'),
                $this->line('ch_unknown', '50.00', '5.50'),
            ),
            $this->ledgerCharge('ch_1', '100.00'),
        );
        $repository->persist($settlement);

        $restored = $repository->retrieve(SettlementId::fromString('settle-1'));

        self::assertTrue($restored->provider()->equals(Provider::fromString('stripe')));
        self::assertTrue($restored->payout()->equals($this->payoutRef('po_1')));
        self::assertTrue($restored->declaredPayout()->isEqualTo($this->gbp('90.00')));
        self::assertCount(1, $restored->matchedLines());
        self::assertTrue($restored->matchedLines()[0]->equals($this->line('ch_1', '100.00', '3.00')));
        self::assertCount(1, $restored->unmatchedLines());
        self::assertCount(2, $restored->recordedTransactions());
        self::assertCount(2, $restored->discrepancies());
        self::assertFalse($restored->isReconciled());
    }
}
