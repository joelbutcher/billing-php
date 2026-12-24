<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliation;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliationResult;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementReconciliation::class)]
#[CoversClass(SettlementReconciliationResult::class)]
final class SettlementReconciliationTest extends TestCase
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

    private function payoutRef(string $id = 'po_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'payout', $id);
    }

    /** The ledger fact a report line is matched against. */
    private function ledger(ExternalRef $ref, string $amount): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $ref->id),
            new Charge(),
            $this->gbp($amount),
            $ref,
            new Provenance(ProvenanceType::Payment, 'pay-' . $ref->id),
            Instant::of(self::SETTLED_AT),
        );
    }

    private function ledgerCharge(string $id, string $amount): Transaction
    {
        return $this->ledger($this->charge($id), $amount);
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

    private function refundRef(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'refund', $id);
    }

    private function refundLine(string $id, string $gross, string $fee): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Refund,
            $this->refundRef($id),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    private function report(string $declared, SettlementLine ...$lines): SettlementReport
    {
        return new SettlementReport(
            Provider::fromString('stripe'),
            $this->payoutRef(),
            $this->gbp($declared),
            Instant::of(self::SETTLED_AT),
            ...$lines,
        );
    }

    private function reconcile(SettlementReport $report, Transaction ...$known): SettlementReconciliationResult
    {
        return $this->reconcileWith($report, ReconciliationFacts::of(...$known));
    }

    private function reconcileWith(SettlementReport $report, ReconciliationFacts $facts): SettlementReconciliationResult
    {
        return SettlementReconciliation::reconcile(
            SettlementId::fromString('settle-1'),
            $report,
            new SequentialIdGenerator(),
            $facts,
        );
    }

    /**
     * A known ledger fact of a type the transaction-type registry does not decode to itself.
     *
     * @param non-empty-string $wireName
     */
    private function foreign(string $id, string $wireName): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $id),
            new RegistryOnlyType($wireName),
            $this->gbp('100.00'),
            $this->charge($id),
            new Provenance(ProvenanceType::Payment, 'pay-' . $id),
            Instant::of(self::SETTLED_AT),
        );
    }

    #[Test]
    public function aKnownTransactionOfAnUnregisteredTypeIsRefusedEvenWhenNoDiscrepancyCarriesIt(): void
    {
        // The report settles only ch_1, cleanly, so ch_2 would appear in no event. It is refused
        // anyway: the ledger never records an unregistered type, so this fact is broken wiring.
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "transfer" is not registered');

        $this->reconcile(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
            $this->foreign('ch_2', 'transfer'),
        );
    }

    #[Test]
    public function aKnownTransactionWhoseTypeReusesABuiltInWireNameIsRefused(): void
    {
        // Recorded in a discrepancy, it would replay as the built-in Fee.
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "fee" is registered to ' . Fee::class);

        $this->reconcile($this->report('90.00', $this->line('ch_1', '93.00', '3.00')), $this->foreign('ch_1', 'fee'));
    }

    #[Test]
    public function aCleanReportMatchesItsLineAndProducesFeeAndPayoutFacts(): void
    {
        $result = $this->reconcile(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals($this->line('ch_1', '100.00', '3.00')));
        self::assertSame([], $result->discrepancies);
        self::assertTrue($result->isReconciled());

        self::assertCount(1, $result->fees);
        $fee = $result->fees[0];
        self::assertInstanceOf(Fee::class, $fee->type);
        self::assertTrue($fee->money->isEqualTo($this->gbp('3.00')));
        self::assertTrue($fee->externalRef->equals($this->charge('ch_1')));
        self::assertSame(ProvenanceType::Settlement->value, $fee->provenance->type);
        self::assertSame('settle-1', $fee->provenance->reference);
        self::assertTrue($fee->occurredAt->isEqualTo(Instant::of(self::SETTLED_AT)));

        $payout = $result->payout->expect('a positive declared payout always yields a payout fact');
        self::assertInstanceOf(Payout::class, $payout->type);
        self::assertTrue($payout->money->isEqualTo($this->gbp('97.00')));
        self::assertTrue($payout->externalRef->equals($this->payoutRef()));
        self::assertSame(ProvenanceType::Settlement->value, $payout->provenance->type);
        self::assertSame('settle-1', $payout->provenance->reference);
        self::assertTrue($payout->occurredAt->isEqualTo(Instant::of(self::SETTLED_AT)));
    }

    #[Test]
    public function transactionIdsComeFromTheGeneratorInFeeThenPayoutOrder(): void
    {
        $expected = new SequentialIdGenerator();

        $result = $this->reconcile(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertTrue($result->fees[0]->id->equals(TransactionId::fromString($expected->ulid())));
        self::assertTrue(
            $result
                ->payout->expect('a positive declared payout always yields a payout fact')
                ->id->equals(TransactionId::fromString($expected->ulid())),
        );
    }

    #[Test]
    public function aZeroFeeMatchedLineProducesNoFeeTransaction(): void
    {
        $result = $this->reconcile(
            $this->report('50.00', $this->line('ch_1', '50.00', '0.00')),
            $this->ledgerCharge('ch_1', '50.00'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->fees);
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function anUnknownLineRaisesAnUnmatchedDiscrepancyAndRecordsNoFee(): void
    {
        $result = $this->reconcile($this->report('47.00', $this->line('ch_unknown', '50.00', '3.00')));

        self::assertSame([], $result->matched);
        self::assertSame([], $result->fees);
        self::assertFalse($result->isReconciled());
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_unknown',
            '50.00',
            '3.00',
        ))));
    }

    #[Test]
    public function aMixedReportPartitionsLinesAndOnlyMatchedLinesProduceFees(): void
    {
        $result = $this->reconcile(
            $this->report('141.50', $this->line('ch_1', '100.00', '3.00'), $this->line('ch_unknown', '50.00', '5.50')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals($this->line('ch_1', '100.00', '3.00')));
        self::assertCount(1, $result->fees);
        self::assertTrue($result->fees[0]->externalRef->equals($this->charge('ch_1')));
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_unknown',
            '50.00',
            '5.50',
        ))));
    }

    #[Test]
    public function anUnmatchedLineNeverStopsLaterLinesFromMatching(): void
    {
        $result = $this->reconcile(
            $this->report('141.50', $this->line('ch_unknown', '50.00', '5.50'), $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals($this->line('ch_1', '100.00', '3.00')));
        self::assertCount(1, $result->fees);
        self::assertTrue($result->fees[0]->externalRef->equals($this->charge('ch_1')));
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_unknown',
            '50.00',
            '5.50',
        ))));
    }

    #[Test]
    public function feesFollowTheReportLineOrder(): void
    {
        $result = $this->reconcile(
            $this->report('141.50', $this->line('ch_1', '100.00', '3.00'), $this->line('ch_2', '50.00', '5.50')),
            $this->ledgerCharge('ch_1', '100.00'),
            $this->ledgerCharge('ch_2', '50.00'),
        );

        self::assertCount(2, $result->fees);
        self::assertTrue($result->fees[0]->externalRef->equals($this->charge('ch_1')));
        self::assertTrue($result->fees[0]->money->isEqualTo($this->gbp('3.00')));
        self::assertTrue($result->fees[1]->externalRef->equals($this->charge('ch_2')));
        self::assertTrue($result->fees[1]->money->isEqualTo($this->gbp('5.50')));
    }

    #[Test]
    public function aDeclaredPayoutTheLinesDoNotAddUpToRaisesAMismatchButStillRecordsThePayout(): void
    {
        $result = $this->reconcile(
            $this->report('90.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertFalse($result->isReconciled());
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('90.00'),
            $this->gbp('97.00'),
        )));
        self::assertTrue(
            $result
                ->payout->expect('the declared payout is recorded even when reconciliation disagrees')
                ->money->isEqualTo($this->gbp('90.00')),
        );
    }

    #[Test]
    public function aZeroDeclaredPayoutThatReconcilesRecordsNoPayoutTransaction(): void
    {
        $result = $this->reconcile(
            $this->report('0.00', $this->line('ch_1', '3.00', '3.00')),
            $this->ledgerCharge('ch_1', '3.00'),
        );

        self::assertTrue($result->payout->isNone());
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function aZeroDeclaredPayoutThatDoesNotReconcileStillRaisesTheMismatch(): void
    {
        $result = $this->reconcile(
            $this->report('0.00', $this->line('ch_1', '10.00', '3.00')),
            $this->ledgerCharge('ch_1', '10.00'),
        );

        self::assertTrue($result->payout->isNone());
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('0.00'),
            $this->gbp('7.00'),
        )));
    }

    #[Test]
    public function aLineSettlingLessThanTheLedgerRecordsRaisesAnAmountMismatch(): void
    {
        $ledger = $this->ledgerCharge('ch_1', '100.00');

        $result = $this->reconcile($this->report('96.99', $this->line('ch_1', '99.99', '3.00')), $ledger);

        self::assertFalse($result->isReconciled());
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::amountMismatch(
            $this->line('ch_1', '99.99', '3.00'),
            $ledger,
        )));
    }

    #[Test]
    public function anAmountMismatchedLineIsStillMatchedAndStillRecordsItsFee(): void
    {
        $result = $this->reconcile(
            $this->report('96.99', $this->line('ch_1', '99.99', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        // The gateway kept the fee and paid the net out whatever the ledger says the
        // charge was; the disagreement is raised alongside those facts, never instead.
        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals($this->line('ch_1', '99.99', '3.00')));
        self::assertCount(1, $result->fees);
        self::assertTrue($result->fees[0]->money->isEqualTo($this->gbp('3.00')));
        self::assertTrue($result->payout->isSome());
    }

    #[Test]
    public function aLineSettlingMoreThanTheLedgerRecordsAlsoRaisesAnAmountMismatch(): void
    {
        $result = $this->reconcile(
            $this->report('107.00', $this->line('ch_1', '110.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertCount(1, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $result->discrepancies[0]->kind);
    }

    #[Test]
    public function amountMismatchesAndUnmatchedLinesInterleaveInReportOrder(): void
    {
        $ledger = $this->ledgerCharge('ch_2', '100.00');

        $result = $this->reconcile(
            $this->report('140.50', $this->line('ch_unknown', '50.00', '5.50'), $this->line('ch_2', '99.00', '3.00')),
            $ledger,
        );

        self::assertCount(2, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::UnmatchedLine, $result->discrepancies[0]->kind);
        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $result->discrepancies[1]->kind);
    }

    #[Test]
    public function aLineMatchingALedgerAmountInAnotherCurrencyRaisesAnAmountMismatch(): void
    {
        $ledgerInEuros = new Transaction(
            TransactionId::fromString('txn-eur'),
            new Charge(),
            Money::of('100.00', 'EUR'),
            $this->charge('ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay-1'),
            Instant::of(self::SETTLED_AT),
        );

        $result = $this->reconcile($this->report('97.00', $this->line('ch_1', '100.00', '3.00')), $ledgerInEuros);

        self::assertCount(1, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $result->discrepancies[0]->kind);
    }

    #[Test]
    public function theFirstKnownTransactionForAReferenceIsTheOneMatchedAgainst(): void
    {
        $result = $this->reconcile(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
            $this->ledger($this->charge('ch_1'), '55.00'),
        );

        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function aRefundOnlyReportReconcilesAgainstItsNegativePayout(): void
    {
        $result = $this->reconcile(
            $this->report('-48.50', $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->discrepancies);
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function aReportMixingSalesAndRefundsReconcilesOnTheSignedTotal(): void
    {
        $result = $this->reconcile(
            $this->report('48.50', $this->line('ch_1', '100.00', '3.00'), $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledgerCharge('ch_1', '100.00'),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(2, $result->matched);
        self::assertTrue($result->isReconciled());
        self::assertTrue(
            $result
                ->payout->expect('a positive declared payout always yields a payout fact')
                ->money->isEqualTo($this->gbp('48.50')),
        );
    }

    #[Test]
    public function aNegativeDeclaredPayoutIsRecordedAsAPayoutReversalOfItsMagnitude(): void
    {
        // The gateway debited the merchant's bank. A Transaction amount is strictly
        // positive, so the fact carries the magnitude and the type carries the
        // direction — recorded as a Payout it would post that debit as a credit.
        $result = $this->reconcile(
            $this->report('-48.50', $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        $payout = $result->payout->expect('a negative declared payout yields a payout reversal fact');
        self::assertInstanceOf(PayoutReversal::class, $payout->type);
        self::assertTrue($payout->money->isEqualTo($this->gbp('48.50')));
        self::assertTrue($payout->externalRef->equals($this->payoutRef()));
        self::assertSame(ProvenanceType::Settlement->value, $payout->provenance->type);
        self::assertSame('settle-1', $payout->provenance->reference);
        self::assertTrue($payout->occurredAt->isEqualTo(Instant::of(self::SETTLED_AT)));
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function aReturnedFeeIsRecordedAsAFeeReversalOfItsMagnitude(): void
    {
        // A negative fee is money the gateway handed back; recorded as a Fee it
        // would post as one more fee taken.
        $result = $this->reconcile(
            $this->report('-48.50', $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(1, $result->fees);
        $fee = $result->fees[0];
        self::assertInstanceOf(FeeReversal::class, $fee->type);
        self::assertTrue($fee->money->isEqualTo($this->gbp('1.50')));
        self::assertTrue($fee->externalRef->equals($this->refundRef('re_1')));
        self::assertSame(ProvenanceType::Settlement->value, $fee->provenance->type);
        self::assertSame('settle-1', $fee->provenance->reference);
        self::assertTrue($fee->occurredAt->isEqualTo(Instant::of(self::SETTLED_AT)));
    }

    #[Test]
    public function aRefundThatAttractsARefundChargeRecordsAnOrdinaryFee(): void
    {
        // The other way a refund can treat the fee: the gateway keeps more money,
        // so it is a fee taken, not one handed back.
        $result = $this->reconcile(
            $this->report('-50.50', $this->refundLine('re_1', '-50.00', '0.50')),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(1, $result->fees);
        self::assertInstanceOf(Fee::class, $result->fees[0]->type);
        self::assertTrue($result->fees[0]->money->isEqualTo($this->gbp('0.50')));
    }

    #[Test]
    public function keptAndReturnedFeesAreEachRecordedTheirOwnWayInReportOrder(): void
    {
        $result = $this->reconcile(
            $this->report('48.50', $this->line('ch_1', '100.00', '3.00'), $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledgerCharge('ch_1', '100.00'),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(2, $result->fees);
        self::assertInstanceOf(Fee::class, $result->fees[0]->type);
        self::assertTrue($result->fees[0]->money->isEqualTo($this->gbp('3.00')));
        self::assertInstanceOf(FeeReversal::class, $result->fees[1]->type);
        self::assertTrue($result->fees[1]->money->isEqualTo($this->gbp('1.50')));
        self::assertInstanceOf(
            Payout::class,
            $result->payout->expect('a positive declared payout always yields a payout fact')->type,
        );
    }

    #[Test]
    public function aRefundLineDisagreeingWithTheLedgerStillRaisesAnAmountMismatch(): void
    {
        $result = $this->reconcile(
            $this->report('-48.50', $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledger($this->refundRef('re_1'), '45.00'),
        );

        self::assertCount(1, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $result->discrepancies[0]->kind);
    }

    #[Test]
    public function aNegativeDeclaredPayoutTheLinesDoNotAddUpToStillRaisesTheMismatch(): void
    {
        $result = $this->reconcile(
            $this->report('-40.00', $this->refundLine('re_1', '-50.00', '-1.50')),
            $this->ledger($this->refundRef('re_1'), '50.00'),
        );

        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('-40.00'),
            $this->gbp('-48.50'),
        )));

        // The DECLARED amount is what the bank saw move, so it is what is recorded.
        $payout = $result->payout->expect('the declared payout is recorded even when reconciliation disagrees');
        self::assertInstanceOf(PayoutReversal::class, $payout->type);
        self::assertTrue($payout->money->isEqualTo($this->gbp('40.00')));
    }

    #[Test]
    public function aChargeThisReportDoesNotSettleIsRaisedWhenTheLedgerCallsItOverdue(): void
    {
        // The unsettled-ageing control, and the one that catches a PSP quietly
        // withholding funds: a charge the ledger has been carrying that no report
        // ever accounts for.
        $overdue = $this->ledgerCharge('ch_old', '75.00');

        $result = $this->reconcileWith(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            ReconciliationFacts::of($this->ledgerCharge('ch_1', '100.00'), $overdue)->outstanding($overdue),
        );

        self::assertFalse($result->isReconciled());
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unsettledTransaction($overdue)));
    }

    #[Test]
    public function anOutstandingChargeThisReportDoesSettleIsNotRaised(): void
    {
        $overdue = $this->ledgerCharge('ch_1', '100.00');

        $result = $this->reconcileWith(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            ReconciliationFacts::of($overdue)->outstanding($overdue),
        );

        self::assertSame([], $result->discrepancies);
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function anOutstandingChargeIsStillRaisedWhenTheLineSettlingItDivergesOnAmount(): void
    {
        // The report DID account for it, so the ageing control is satisfied; the
        // amount disagreement is a separate fact and the only one raised.
        $overdue = $this->ledgerCharge('ch_1', '100.00');

        $result = $this->reconcileWith(
            $this->report('96.99', $this->line('ch_1', '99.99', '3.00')),
            ReconciliationFacts::of($overdue)->outstanding($overdue),
        );

        self::assertCount(1, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $result->discrepancies[0]->kind);
    }

    #[Test]
    public function whatIsMissingFromTheReportIsRaisedAfterWhatIsWrongInIt(): void
    {
        $overdue = $this->ledgerCharge('ch_old', '75.00');

        $result = $this->reconcileWith(
            $this->report('90.00', $this->line('ch_unknown', '100.00', '3.00')),
            ReconciliationFacts::of($overdue)->outstanding($overdue),
        );

        self::assertCount(3, $result->discrepancies);
        self::assertSame(SettlementDiscrepancyKind::UnmatchedLine, $result->discrepancies[0]->kind);
        self::assertSame(SettlementDiscrepancyKind::PayoutMismatch, $result->discrepancies[1]->kind);
        self::assertSame(SettlementDiscrepancyKind::UnsettledTransaction, $result->discrepancies[2]->kind);
    }

    #[Test]
    public function everyOutstandingChargeTheReportMissesIsRaisedInTheOrderHandedIn(): void
    {
        $first = $this->ledgerCharge('ch_old_1', '75.00');
        $second = $this->ledgerCharge('ch_old_2', '25.00');

        $result = $this->reconcileWith(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            ReconciliationFacts::of($this->ledgerCharge('ch_1', '100.00'), $first, $second)->outstanding(
                $first,
                $second,
            ),
        );

        self::assertCount(2, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unsettledTransaction($first)));
        self::assertTrue($result->discrepancies[1]->equals(SettlementDiscrepancy::unsettledTransaction($second)));
    }

    #[Test]
    public function anOutstandingChargeThisReportSettlesDoesNotHideOneItMissesAfterIt(): void
    {
        // The ageing control walks every outstanding transaction. One the report did
        // settle is passed over, and the overdue charge listed after it is still raised.
        $settled = $this->ledgerCharge('ch_1', '100.00');
        $missed = $this->ledgerCharge('ch_old', '75.00');

        $result = $this->reconcileWith(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            ReconciliationFacts::of($settled, $missed)->outstanding($settled, $missed),
        );

        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unsettledTransaction($missed)));
    }

    #[Test]
    public function matchingRequiresTheWholeReferenceNotJustTheId(): void
    {
        $refundRefWithSameId = new ExternalRef(Provider::fromString('stripe'), 'refund', 'ch_1');

        $result = $this->reconcile(
            $this->report('97.00', $this->line('ch_1', '100.00', '3.00')),
            $this->ledger($refundRefWithSameId, '100.00'),
        );

        self::assertSame([], $result->matched);
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(SettlementDiscrepancy::unmatchedLine($this->line(
            'ch_1',
            '100.00',
            '3.00',
        ))));
    }

    #[Test]
    public function duplicateLinesForOneKnownChargeEachMatch(): void
    {
        $result = $this->reconcile(
            $this->report('194.00', $this->line('ch_1', '100.00', '3.00'), $this->line('ch_1', '100.00', '3.00')),
            $this->ledgerCharge('ch_1', '100.00'),
        );

        self::assertCount(2, $result->matched);
        self::assertCount(2, $result->fees);
        self::assertTrue($result->isReconciled());
    }
}
