<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementReport::class)]
final class LenderStatementReportTest extends TestCase
{
    private function line(
        string $id = 'ADV-1',
        string $amount = '900.00',
        string $currency = 'GBP',
        string $lender = 'acme_lender',
        string $type = 'advance',
    ): LenderStatementLine {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString($lender), $type, $id),
            Money::of($amount, $currency),
        );
    }

    private function report(string $reference, LenderStatementLine ...$lines): LenderStatementReport
    {
        return new LenderStatementReport(
            Provider::fromString('acme_lender'),
            $reference,
            Money::of('500.00', 'GBP'),
            Instant::of(1_750_000_000),
            ...$lines,
        );
    }

    #[Test]
    public function aReportCarriesTheLenderReferenceNetTimeAndLines(): void
    {
        $report = $this->report('STMT-2026-11', $this->line());

        self::assertTrue($report->lender->equals(Provider::fromString('acme_lender')));
        self::assertSame('STMT-2026-11', $report->reference);
        self::assertTrue($report->net->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($report->issuedAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(1, $report->lines);
        self::assertTrue($report->lines->at(0)->equals($this->line()));
    }

    #[Test]
    public function anEmptyReferenceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lender statement needs a reference.');

        $this->report('');
    }

    #[Test]
    public function aLineInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every lender statement line must share the net currency.');

        $this->report('STMT-2026-11', $this->line(currency: 'EUR'));
    }

    #[Test]
    public function aLineNamingAnotherLenderIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every lender statement line must belong to the statement lender.');

        $this->report('STMT-2026-11', $this->line(lender: 'other_lender'));
    }

    #[Test]
    public function theSameReferenceTwiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lender statement cannot carry the same reference twice.');

        $this->report('STMT-2026-11', $this->line('ADV-1', type: 'a'), $this->line('ADV-1', type: 'b'));
    }

    #[Test]
    public function aStatementMayCarryNoLines(): void
    {
        $report = $this->report('STMT-2026-11');

        self::assertCount(0, $report->lines);
        self::assertTrue($report->linesTotal()->isEqualTo(Money::of('0.00', 'GBP')));
    }

    #[Test]
    public function linesTotalAddsSignedAmounts(): void
    {
        $report = $this->report('STMT-2026-11', $this->line('ADV-1', '900.00'), $this->line('ADV-2', '-400.00'));

        self::assertTrue($report->linesTotal()->isEqualTo(Money::of('500.00', 'GBP')));
    }
}
