<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementReport::class)]
final class SettlementReportTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function stripe(): Provider
    {
        return Provider::fromString('stripe');
    }

    private function payoutRef(string $id = 'po_1'): ExternalRef
    {
        return new ExternalRef($this->stripe(), 'payout', $id);
    }

    private function line(string $charge, string $gross, string $fee): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            new ExternalRef($this->stripe(), 'charge', $charge),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    private function report(string $declared, SettlementLine ...$lines): SettlementReport
    {
        return new SettlementReport(
            $this->stripe(),
            $this->payoutRef(),
            $this->gbp($declared),
            Instant::of(1_750_000_000),
            ...$lines,
        );
    }

    #[Test]
    public function aReportCarriesTheProviderPayoutDeclaredAmountTimeAndLines(): void
    {
        $report = $this->report('97.00', $this->line('ch_1', '100.00', '3.00'));

        self::assertTrue($report->provider->equals($this->stripe()));
        self::assertTrue($report->payout->equals($this->payoutRef()));
        self::assertTrue($report->declaredPayout->isEqualTo($this->gbp('97.00')));
        self::assertTrue($report->settledAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(1, $report->lines);
        self::assertTrue($report->lines->at(0)->equals($this->line('ch_1', '100.00', '3.00')));
    }

    #[Test]
    public function aReportWithoutLinesIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement report must carry at least one line.');

        $this->report('97.00');
    }

    #[Test]
    public function aNegativeDeclaredPayoutIsAccepted(): void
    {
        // Refunds and chargebacks exceeding sales in a period: the PSP debits the
        // merchant's bank rather than paying out. Routine for a low-volume merchant
        // and after any large chargeback.
        $report = $this->report('-1.00', $this->line('ch_1', '100.00', '3.00'));

        self::assertTrue($report->declaredPayout->isEqualTo($this->gbp('-1.00')));
    }

    #[Test]
    public function aZeroDeclaredPayoutIsAllowed(): void
    {
        $report = $this->report('0.00', $this->line('ch_1', '3.00', '3.00'));

        self::assertTrue($report->declaredPayout->isZero());
    }

    #[Test]
    public function aLineInAnotherCurrencyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every settlement line must share the declared payout currency.');

        $this->report(
            '97.00',
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef($this->stripe(), 'charge', 'ch_eur'),
                Money::of('100.00', 'EUR'),
                Money::of('3.00', 'EUR'),
            ),
        );
    }

    #[Test]
    public function aPayoutReferenceFromAnotherProviderIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement report payout reference must belong to the report provider.');

        new SettlementReport(
            $this->stripe(),
            new ExternalRef(Provider::fromString('adyen'), 'payout', 'po_1'),
            $this->gbp('97.00'),
            Instant::of(1_750_000_000),
            $this->line('ch_1', '100.00', '3.00'),
        );
    }

    #[Test]
    public function aLineReferenceFromAnotherProviderIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every settlement line reference must belong to the report provider.');

        $this->report(
            '97.00',
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('adyen'), 'charge', 'ch_1'),
                $this->gbp('100.00'),
                $this->gbp('3.00'),
            ),
        );
    }

    #[Test]
    public function totalsSumEveryLine(): void
    {
        $report = $this->report('141.50', $this->line('ch_1', '100.00', '3.00'), $this->line('ch_2', '50.00', '5.50'));

        self::assertTrue($report->grossTotal()->isEqualTo($this->gbp('150.00')));
        self::assertTrue($report->feeTotal()->isEqualTo($this->gbp('8.50')));
        self::assertTrue($report->expectedPayout()->isEqualTo($this->gbp('141.50')));
    }

    private function refundLine(string $charge, string $gross, string $fee): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Refund,
            new ExternalRef($this->stripe(), 'refund', $charge),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    #[Test]
    public function totalsSumSignedLinesOfEveryType(): void
    {
        $report = $this->report(
            '48.50',
            $this->line('ch_1', '100.00', '3.00'),
            $this->refundLine('re_1', '-50.00', '-1.50'),
        );

        self::assertTrue($report->grossTotal()->isEqualTo($this->gbp('50.00')));
        self::assertTrue($report->feeTotal()->isEqualTo($this->gbp('1.50')));
        self::assertTrue($report->expectedPayout()->isEqualTo($this->gbp('48.50')));
    }

    #[Test]
    public function aPeriodWhoseRefundsOutweighItsSalesExpectsANegativePayout(): void
    {
        $report = $this->report('-48.50', $this->refundLine('re_1', '-50.00', '-1.50'));

        self::assertTrue($report->expectedPayout()->isEqualTo($this->gbp('-48.50')));
        self::assertTrue($report->declaredPayout->isEqualTo($report->expectedPayout()));
    }

    #[Test]
    public function theExpectedPayoutMayBeNegativeWhenFeesExceedGross(): void
    {
        $report = $this->report('0.00', $this->line('ch_1', '1.00', '1.50'));

        self::assertTrue($report->expectedPayout()->isEqualTo($this->gbp('-0.50')));
    }
}
