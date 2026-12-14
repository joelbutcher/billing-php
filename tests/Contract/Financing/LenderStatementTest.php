<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementAggregateRoot;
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
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class LenderStatementTest extends TestCase
{
    private const int ISSUED_AT = 1_750_000_000;

    /**
     * @return AggregateScenario<LenderStatement>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(LenderStatement::class, LenderStatementId::fromString('lst_1'));
    }

    private static function ingest(LenderStatementReport $report, Transaction ...$known): LenderStatement
    {
        return LenderStatement::ingest(
            new IngestLenderStatement(
                LenderStatementId::fromString('lst_1'),
                $report,
                TransactionId::fromString('txn-net-1'),
                LenderStatementFacts::of(...$known),
            ),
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

    private static function line(string $id, string $amount): LenderStatementLine
    {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString('acme_lender'), 'lender_advance', $id),
            Money::of($amount, 'GBP'),
        );
    }

    private static function fact(
        TransactionType $type,
        string $amount,
        string $refId,
        string $lender = 'acme_lender',
        string $currency = 'GBP',
    ): Transaction {
        return new Transaction(
            TransactionId::fromString('txn-' . $refId),
            $type,
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString($lender), 'lender_advance', $refId),
            new Provenance(ProvenanceType::Manual, 'fact-' . $refId),
            Instant::of(self::ISSUED_AT),
        );
    }

    private static function netTransaction(string $amount): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-net-1'),
            new LenderSettlement(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'lender_settlement', 'STMT-2026-11'),
            new Provenance(ProvenanceType::LenderStatement, 'lst_1'),
            Instant::of(self::ISSUED_AT),
        );
    }

    #[Test]
    public function ingestRecordsInNarrativeOrder(): void
    {
        $advance = self::line('ADV-1', '900.00');
        $unmatched = self::line('FEE-1', '-10.00');
        $report = self::report('890.00', $advance, $unmatched);

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest($report, self::fact(
                new LenderAdvance(),
                '900.00',
                'ADV-1',
            )))
            ->then(
                new LenderStatementIngested($report),
                new LenderStatementLineMatched($advance),
                new LenderStatementDiscrepancyDetected(LenderStatementDiscrepancy::unmatchedLine($unmatched)),
                new LenderStatementNetRecorded(self::netTransaction('890.00')),
            );
    }

    #[Test]
    public function aLineWhoseFigureDisagreesIsAnAmountMismatchAndNotMatched(): void
    {
        $line = self::line('ADV-1', '900.00');
        $report = self::report('900.00', $line);

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest($report, self::fact(
                new LenderAdvance(),
                '800.00',
                'ADV-1',
            )))
            ->then(
                new LenderStatementIngested($report),
                new LenderStatementDiscrepancyDetected(LenderStatementDiscrepancy::amountMismatch($line, Money::of(
                    '800.00',
                    'GBP',
                ))),
                new LenderStatementNetRecorded(self::netTransaction('900.00')),
            )
            ->andState(static function (LenderStatement $statement): void {
                self::assertSame([], $statement->matchedLines());
                self::assertFalse($statement->isReconciled());
            });
    }

    #[Test]
    public function replayRebuildsTheReadMethodsInRecordedOrder(): void
    {
        $first = self::line('ADV-1', '900.00');
        $second = self::line('CLW-1', '-400.00');
        $short = self::line('ADV-2', '300.00');
        $unmatched = self::line('FEE-1', '-10.00');
        $report = self::report('700.00', $first, $short, $second, $unmatched);
        $amountMismatch = LenderStatementDiscrepancy::amountMismatch($short, Money::of('250.00', 'GBP'));
        $unmatchedLine = LenderStatementDiscrepancy::unmatchedLine($unmatched);
        $netMismatch = LenderStatementDiscrepancy::netMismatch(Money::of('700.00', 'GBP'), Money::of('790.00', 'GBP'));

        self::scenario()
            ->given(
                new LenderStatementIngested($report),
                new LenderStatementLineMatched($first),
                new LenderStatementLineMatched($second),
                new LenderStatementDiscrepancyDetected($amountMismatch),
                new LenderStatementDiscrepancyDetected($unmatchedLine),
                new LenderStatementDiscrepancyDetected($netMismatch),
                new LenderStatementNetRecorded(self::netTransaction('700.00')),
            )
            ->thenState(static function (LenderStatement $statement) use (
                $first,
                $second,
                $amountMismatch,
                $unmatchedLine,
                $netMismatch,
            ): void {
                self::assertTrue($statement->lender()->equals(Provider::fromString('acme_lender')));
                self::assertSame('STMT-2026-11', $statement->reference());
                self::assertTrue($statement->net()->isEqualTo(Money::of('700.00', 'GBP')));
                self::assertTrue($statement->issuedAt()->isEqualTo(Instant::of(self::ISSUED_AT)));

                $matched = $statement->matchedLines();
                self::assertCount(2, $matched);
                self::assertTrue($matched[0]->equals($first));
                self::assertTrue($matched[1]->equals($second));

                $discrepancies = $statement->discrepancies();
                self::assertCount(3, $discrepancies);
                self::assertTrue($discrepancies[0]->equals($amountMismatch));
                self::assertTrue($discrepancies[1]->equals($unmatchedLine));
                self::assertTrue($discrepancies[2]->equals($netMismatch));
                self::assertFalse($statement->isReconciled());

                $net = $statement->recordedTransaction()->expect('the replayed net was recorded');
                self::assertTrue($net->equals(self::netTransaction('700.00')));
                self::assertFalse($statement->nettedToZero());
            });
    }

    #[Test]
    public function aZeroNetRecordsNettedToZero(): void
    {
        $report = self::report('0.00', self::line('ADV-1', '400.00'), self::line('CLW-1', '-400.00'));

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                $report,
                self::fact(new LenderAdvance(), '400.00', 'ADV-1'),
                self::fact(new AdvanceClawback(), '400.00', 'CLW-1'),
            ))
            ->then(
                new LenderStatementIngested($report),
                new LenderStatementLineMatched(self::line('ADV-1', '400.00')),
                new LenderStatementLineMatched(self::line('CLW-1', '-400.00')),
                new LenderStatementNettedToZero(),
            )
            ->andState(static function (LenderStatement $statement): void {
                self::assertTrue($statement->nettedToZero());
                self::assertTrue($statement->recordedTransaction()->isNone());
                self::assertTrue($statement->isReconciled());
            });
    }

    #[Test]
    public function theReadMethodsReflectTheStatement(): void
    {
        $advance = self::line('ADV-1', '900.00');
        $unmatched = self::line('FEE-1', '-10.00');

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('890.00', $advance, $unmatched),
                self::fact(new LenderAdvance(), '900.00', 'ADV-1'),
            ))
            ->andState(static function (LenderStatement $statement) use ($advance, $unmatched): void {
                self::assertInstanceOf(LenderStatementAggregateRoot::class, $statement);
                self::assertTrue($statement->lender()->equals(Provider::fromString('acme_lender')));
                self::assertSame('STMT-2026-11', $statement->reference());
                self::assertTrue($statement->net()->isEqualTo(Money::of('890.00', 'GBP')));
                self::assertTrue($statement->issuedAt()->isEqualTo(Instant::of(self::ISSUED_AT)));

                self::assertCount(1, $statement->matchedLines());
                self::assertTrue($statement->matchedLines()[0]->equals($advance));

                self::assertCount(1, $statement->discrepancies());
                self::assertTrue($statement->discrepancies()[0]->equals(LenderStatementDiscrepancy::unmatchedLine(
                    $unmatched,
                )));

                $net = $statement->recordedTransaction()->expect('a non-zero net records a transaction');
                self::assertInstanceOf(LenderSettlement::class, $net->type);
                self::assertTrue($net->money->isEqualTo(Money::of('890.00', 'GBP')));
                self::assertFalse($statement->nettedToZero());
            });
    }

    #[Test]
    public function aStatementIsReconciledOnlyWithoutDiscrepancies(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('900.00', self::line('ADV-1', '900.00')),
                self::fact(new LenderAdvance(), '900.00', 'ADV-1'),
            ))
            ->andState(static function (LenderStatement $statement): void {
                self::assertSame([], $statement->discrepancies());
                self::assertTrue($statement->isReconciled());
            });

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(self::report('900.00', self::line(
                'ADV-1',
                '900.00',
            ))))
            ->andState(static function (LenderStatement $statement): void {
                self::assertFalse($statement->isReconciled());
            });
    }

    #[Test]
    public function aKnownTransactionOfAnotherLenderIsRefused(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('900.00', self::line('ADV-1', '900.00')),
                self::fact(new LenderAdvance(), '900.00', 'ADV-1', 'other_lender'),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'belong to the statement lender');
    }

    #[Test]
    public function aKnownTransactionInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('900.00', self::line('ADV-1', '900.00')),
                self::fact(new LenderAdvance(), '900.00', 'ADV-1', 'acme_lender', 'EUR'),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'share the statement currency');
    }

    #[Test]
    public function aFeeFactIsRefused(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('900.00', self::line('ADV-1', '900.00')),
                self::fact(new Fee(), '10.00', 'FEE-1'),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'must be a lender advance fact');
    }

    #[Test]
    public function theSameKnownTransactionTwiceIsRefused(): void
    {
        $advance = self::fact(new LenderAdvance(), '450.00', 'ADV-1');

        self::scenario()
            ->whenCreating(static fn(): LenderStatement => self::ingest(
                self::report('900.00', self::line('ADV-1', '900.00')),
                $advance,
                $advance,
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'must be distinct');
    }
}
