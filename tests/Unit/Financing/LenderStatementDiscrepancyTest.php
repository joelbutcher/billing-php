<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementDiscrepancy::class)]
final class LenderStatementDiscrepancyTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(string $id = 'ADV-1', string $amount = '900.00'): LenderStatementLine
    {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id),
            $this->gbp($amount),
        );
    }

    #[Test]
    public function anUnmatchedLineCarriesTheLineAndNothingToCompareItWith(): void
    {
        $discrepancy = LenderStatementDiscrepancy::unmatchedLine($this->line());

        self::assertSame(LenderStatementDiscrepancyKind::UnmatchedLine, $discrepancy->kind);
        self::assertTrue(
            $discrepancy->reference->expect('an unmatched line names its resource')->equals($this->line()->reference),
        );
        self::assertTrue($discrepancy->stated->isEqualTo($this->gbp('900.00')));
        self::assertTrue($discrepancy->against->isNone());
    }

    #[Test]
    public function anAmountMismatchCarriesTheStatedAndLedgerFigures(): void
    {
        $discrepancy = LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('950.00'));

        self::assertSame(LenderStatementDiscrepancyKind::AmountMismatch, $discrepancy->kind);
        self::assertTrue(
            $discrepancy->reference->expect('an unmatched line names its resource')->equals($this->line()->reference),
        );
        self::assertTrue($discrepancy->stated->isEqualTo($this->gbp('900.00')));
        self::assertTrue(
            $discrepancy
                ->against
                ->expect('a mismatch carries the figure it disagrees with')
                ->isEqualTo($this->gbp('950.00')),
        );
    }

    #[Test]
    public function anAmountMismatchWithEqualFiguresIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount mismatch requires the statement and ledger figures to differ.');

        LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('900.00'));
    }

    #[Test]
    public function anAmountMismatchAcrossCurrenciesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount mismatch must compare amounts in one currency.');

        LenderStatementDiscrepancy::amountMismatch($this->line(), Money::of('900.00', 'EUR'));
    }

    #[Test]
    public function aNetMismatchCarriesTheNetAndTheLinesTotalWithNoReference(): void
    {
        $discrepancy = LenderStatementDiscrepancy::netMismatch($this->gbp('500.00'), $this->gbp('450.00'));

        self::assertSame(LenderStatementDiscrepancyKind::NetMismatch, $discrepancy->kind);
        self::assertTrue($discrepancy->reference->isNone());
        self::assertTrue($discrepancy->stated->isEqualTo($this->gbp('500.00')));
        self::assertTrue(
            $discrepancy
                ->against
                ->expect('a mismatch carries the figure it disagrees with')
                ->isEqualTo($this->gbp('450.00')),
        );
    }

    #[Test]
    public function aNetMismatchWithEqualFiguresIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A net mismatch requires the net and the lines total to differ.');

        LenderStatementDiscrepancy::netMismatch($this->gbp('500.00'), $this->gbp('500.00'));
    }

    #[Test]
    public function aNetMismatchAcrossCurrenciesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A net mismatch must compare amounts in one currency.');

        LenderStatementDiscrepancy::netMismatch($this->gbp('500.00'), Money::of('450.00', 'EUR'));
    }

    #[Test]
    public function equalDiscrepanciesAreEqual(): void
    {
        self::assertTrue(LenderStatementDiscrepancy::unmatchedLine($this->line())->equals(
            LenderStatementDiscrepancy::unmatchedLine($this->line()),
        ));
        self::assertTrue(LenderStatementDiscrepancy::amountMismatch(
            $this->line(),
            $this->gbp('950.00'),
        )->equals(LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('950.00'))));
        self::assertTrue(LenderStatementDiscrepancy::netMismatch(
            $this->gbp('500.00'),
            $this->gbp('450.00'),
        )->equals(LenderStatementDiscrepancy::netMismatch($this->gbp('500.00'), $this->gbp('450.00'))));
    }

    #[Test]
    public function discrepanciesDifferingInAnyFieldAreNotEqual(): void
    {
        $base = LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('950.00'));

        // kind (and the presence of a reference)
        self::assertFalse($base->equals(LenderStatementDiscrepancy::netMismatch(
            $this->gbp('900.00'),
            $this->gbp('950.00'),
        )));
        self::assertFalse(LenderStatementDiscrepancy::netMismatch($this->gbp('900.00'), $this->gbp('950.00'))->equals(
            $base,
        ));
        // reference
        self::assertFalse($base->equals(LenderStatementDiscrepancy::amountMismatch(
            $this->line('ADV-2'),
            $this->gbp('950.00'),
        )));
        // stated
        self::assertFalse($base->equals(LenderStatementDiscrepancy::amountMismatch(
            $this->line('ADV-1', '910.00'),
            $this->gbp('950.00'),
        )));
        // against
        self::assertFalse($base->equals(LenderStatementDiscrepancy::amountMismatch(
            $this->line(),
            $this->gbp('960.00'),
        )));
        // against present on one side only
        self::assertFalse($base->equals(LenderStatementDiscrepancy::unmatchedLine($this->line())));
        self::assertFalse(LenderStatementDiscrepancy::unmatchedLine($this->line())->equals($base));
    }
}
