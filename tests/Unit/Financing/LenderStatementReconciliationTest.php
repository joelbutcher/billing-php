<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderStatementReconciliation;
use JoelButcher\Billing\Core\Financing\LenderStatementReconciliationResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementReconciliation::class)]
#[CoversClass(LenderStatementReconciliationResult::class)]
final class LenderStatementReconciliationTest extends TestCase
{
    private const int ISSUED_AT = 1_750_000_000;

    #[Test]
    public function matchingLinesBookTheNet(): void
    {
        $result = self::reconcile(
            self::report('500.00', self::line('ADV-1', '900.00'), self::line('CLW-1', '-400.00')),
            self::fact(new LenderAdvance(), '900.00', 'ADV-1'),
            self::fact(new AdvanceClawback(), '400.00', 'CLW-1'),
        );

        self::assertCount(2, $result->matched);
        self::assertTrue($result->matched[0]->equals(self::line('ADV-1', '900.00')));
        self::assertTrue($result->matched[1]->equals(self::line('CLW-1', '-400.00')));
        self::assertSame([], $result->discrepancies);
        self::assertTrue($result->isReconciled());

        $net = $result->net->expect('a non-zero net records a transaction');

        self::assertInstanceOf(LenderSettlement::class, $net->type);
        self::assertTrue($net->money->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertSame(ProvenanceType::LenderStatement, $net->provenance->type);
        self::assertSame('lst_1', $net->provenance->reference);
        self::assertSame('txn-net-1', $net->id->value);
    }

    #[Test]
    public function aLineNothingRecordsIsUnmatchedAndTheNetIsStillBooked(): void
    {
        $unmatched = self::line('FEE-1', '-10.00');

        $result = self::reconcile(
            self::report('890.00', self::line('ADV-1', '900.00'), $unmatched),
            self::fact(new LenderAdvance(), '900.00', 'ADV-1'),
        );

        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals(self::line('ADV-1', '900.00')));
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(LenderStatementDiscrepancy::unmatchedLine($unmatched)));
        self::assertFalse($result->isReconciled());

        $net = $result->net->expect('the net is booked whatever the discrepancies');

        self::assertInstanceOf(LenderSettlement::class, $net->type);
        self::assertTrue($net->money->isEqualTo(Money::of('890.00', 'GBP')));
    }

    #[Test]
    public function anEarlyEndingSumsItsFactsUnderOneReference(): void
    {
        $facts = [
            self::fact(new RefundToLender(), '799.50', 'END-1', txnId: 'txn-END-1-refund'),
            self::fact(new AdvanceClawback(), '0.50', 'END-1', txnId: 'txn-END-1-clawback'),
        ];

        $reconciled = self::reconcile(self::report('-800.00', self::line('END-1', '-800.00')), ...$facts);

        self::assertCount(1, $reconciled->matched);
        self::assertSame([], $reconciled->discrepancies);
        self::assertTrue($reconciled->isReconciled());

        $line = self::line('END-1', '-799.50');
        $short = self::reconcile(self::report('-799.50', $line), ...$facts);

        self::assertSame([], $short->matched);
        self::assertCount(1, $short->discrepancies);
        self::assertTrue($short->discrepancies[0]->equals(LenderStatementDiscrepancy::amountMismatch($line, Money::of(
            '-800.00',
            'GBP',
        ))));

        $net = $short->net->expect('the net is booked whatever the discrepancies');

        self::assertInstanceOf(LenderPayment::class, $net->type);
        self::assertTrue($net->money->isEqualTo(Money::of('799.50', 'GBP')));
    }

    #[Test]
    public function theReferenceTypeIsNotCompared(): void
    {
        $result = self::reconcile(
            self::report('900.00', self::line('ADV-1', '900.00', 'statement_line')),
            self::fact(new LenderAdvance(), '900.00', 'ADV-1', 'lender_advance'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function linesThatDoNotAddUpToTheNetRaiseANetMismatch(): void
    {
        $result = self::reconcile(
            self::report('500.00', self::line('ADV-1', '450.00')),
            self::fact(new LenderAdvance(), '450.00', 'ADV-1'),
        );

        self::assertCount(1, $result->matched);
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(LenderStatementDiscrepancy::netMismatch(
            Money::of('500.00', 'GBP'),
            Money::of('450.00', 'GBP'),
        )));

        $net = $result->net->expect('the declared net is booked, not the lines total');

        self::assertTrue($net->money->isEqualTo(Money::of('500.00', 'GBP')));
    }

    #[Test]
    public function aStatementWithNoLinesAndANetRaisesANetMismatch(): void
    {
        $result = self::reconcile(self::report('10.00'));

        self::assertSame([], $result->matched);
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(LenderStatementDiscrepancy::netMismatch(
            Money::of('10.00', 'GBP'),
            Money::of('0.00', 'GBP'),
        )));

        $net = $result->net->expect('the net is booked whatever the discrepancies');

        self::assertInstanceOf(LenderSettlement::class, $net->type);
        self::assertTrue($net->money->isEqualTo(Money::of('10.00', 'GBP')));
    }

    #[Test]
    public function aStatementWithNoLinesAndAZeroNetIsReconciled(): void
    {
        $result = self::reconcile(self::report('0.00'));

        self::assertSame([], $result->matched);
        self::assertSame([], $result->discrepancies);
        self::assertTrue($result->isReconciled());
        self::assertTrue($result->net->isNone());
    }

    #[Test]
    public function aZeroNetWithMatchedLinesRecordsNoTransaction(): void
    {
        $result = self::reconcile(
            self::report('0.00', self::line('ADV-1', '400.00'), self::line('CLW-1', '-400.00')),
            self::fact(new LenderAdvance(), '400.00', 'ADV-1'),
            self::fact(new AdvanceClawback(), '400.00', 'CLW-1'),
        );

        self::assertCount(2, $result->matched);
        self::assertTrue($result->isReconciled());
        self::assertTrue($result->net->isNone());
    }

    #[Test]
    public function commissionCountsAsTheLenderPaying(): void
    {
        $result = self::reconcile(
            self::report('25.00', self::line('COM-1', '25.00')),
            self::fact(new Commission(), '25.00', 'COM-1', 'commission'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function aCommissionClawbackCountsAsTheBusinessOwing(): void
    {
        $result = self::reconcile(
            self::report('-25.00', self::line('CCB-1', '-25.00')),
            self::fact(new CommissionClawback(), '25.00', 'CCB-1', 'commission_clawback'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function aRefundToTheLenderCountsAsTheBusinessOwing(): void
    {
        $result = self::reconcile(
            self::report('-60.00', self::line('REF-1', '-60.00')),
            self::fact(new RefundToLender(), '60.00', 'REF-1', 'refund_to_lender'),
        );

        self::assertCount(1, $result->matched);
        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function discrepanciesComeInLineOrderThenTheNetMismatch(): void
    {
        $first = self::line('ADV-1', '900.00');
        $second = self::line('FEE-1', '-10.00');
        $third = self::line('ADV-2', '300.00');

        $result = self::reconcile(
            self::report('1000.00', $first, $second, $third),
            self::fact(new LenderAdvance(), '800.00', 'ADV-1'),
            self::fact(new LenderAdvance(), '300.00', 'ADV-2'),
        );

        self::assertCount(3, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(LenderStatementDiscrepancy::amountMismatch($first, Money::of(
            '800.00',
            'GBP',
        ))));
        self::assertTrue($result->discrepancies[1]->equals(LenderStatementDiscrepancy::unmatchedLine($second)));
        self::assertTrue($result->discrepancies[2]->equals(LenderStatementDiscrepancy::netMismatch(
            Money::of('1000.00', 'GBP'),
            Money::of('1190.00', 'GBP'),
        )));
        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->equals($third));
    }

    #[Test]
    public function anAmountMismatchIsNotMatched(): void
    {
        $line = self::line('ADV-1', '900.00');

        $result = self::reconcile(self::report('900.00', $line), self::fact(new LenderAdvance(), '800.00', 'ADV-1'));

        self::assertSame([], $result->matched);
        self::assertCount(1, $result->discrepancies);
        self::assertTrue($result->discrepancies[0]->equals(LenderStatementDiscrepancy::amountMismatch($line, Money::of(
            '800.00',
            'GBP',
        ))));
        self::assertFalse($result->isReconciled());
    }

    #[Test]
    public function theSameKnownTransactionTwiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every known transaction must be distinct.');

        $advance = self::fact(new LenderAdvance(), '450.00', 'ADV-1');

        self::reconcile(self::report('900.00', self::line('ADV-1', '900.00')), $advance, $advance);
    }

    #[Test]
    public function distinctTransactionsUnderOneReferenceAreNotADuplicate(): void
    {
        $result = self::reconcile(
            self::report('900.00', self::line('ADV-1', '900.00')),
            self::fact(new LenderAdvance(), '450.00', 'ADV-1', txnId: 'txn-a'),
            self::fact(new LenderAdvance(), '450.00', 'ADV-1', txnId: 'txn-b'),
        );

        self::assertCount(1, $result->matched);
        self::assertTrue($result->isReconciled());
    }

    #[Test]
    public function aKnownTransactionOfAnotherLenderIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every known transaction must belong to the statement lender.');

        self::reconcile(
            self::report('900.00', self::line('ADV-1', '900.00')),
            self::fact(new LenderAdvance(), '900.00', 'ADV-1', 'lender_advance', 'other_lender'),
        );
    }

    #[Test]
    public function aKnownTransactionInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every known transaction must share the statement currency.');

        self::reconcile(
            self::report('900.00', self::line('ADV-1', '900.00')),
            self::fact(new LenderAdvance(), '900.00', 'ADV-1', 'lender_advance', 'acme_lender', 'EUR'),
        );
    }

    #[Test]
    public function aKnownTransactionOutsideTheLenderFactsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A known transaction must be a lender advance fact.');

        self::reconcile(
            self::report('900.00', self::line('ADV-1', '900.00')),
            self::fact(new Fee(), '10.00', 'FEE-1', 'fee'),
        );
    }

    private static function reconcile(
        LenderStatementReport $report,
        Transaction ...$known,
    ): LenderStatementReconciliationResult {
        return LenderStatementReconciliation::reconcile(
            LenderStatementId::fromString('lst_1'),
            $report,
            TransactionId::fromString('txn-net-1'),
            LenderStatementFacts::of(...$known),
        );
    }

    private static function report(string $net, LenderStatementLine ...$lines): LenderStatementReport
    {
        return new LenderStatementReport(
            Provider::fromString('acme_lender'),
            'STMT-2026-11',
            Money::of($net, 'GBP'),
            Instant::of(self::ISSUED_AT),
            ...$lines,
        );
    }

    private static function line(string $id, string $amount, string $type = 'lender_advance'): LenderStatementLine
    {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString('acme_lender'), $type, $id),
            Money::of($amount, 'GBP'),
        );
    }

    private static function fact(
        TransactionType $type,
        string $amount,
        string $refId,
        string $refType = 'lender_advance',
        string $lender = 'acme_lender',
        string $currency = 'GBP',
        ?string $txnId = null,
    ): Transaction {
        return new Transaction(
            TransactionId::fromString($txnId ?? 'txn-' . $refId),
            $type,
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString($lender), $refType, $refId),
            new Provenance(ProvenanceType::Manual, 'fact-' . $refId),
            Instant::of(self::ISSUED_AT),
        );
    }
}
