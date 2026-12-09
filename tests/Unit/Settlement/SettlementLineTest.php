<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementLine::class)]
final class SettlementLineTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function ref(string $id = 'ch_1', string $type = 'charge'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    private function charge(string $gross = '100.00', string $fee = '3.00'): SettlementLine
    {
        return new SettlementLine(SettlementLineType::Charge, $this->ref(), $this->gbp($gross), $this->gbp($fee));
    }

    private function refund(string $gross = '-50.00', string $fee = '-1.50'): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Refund,
            $this->ref('re_1', 'refund'),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    #[Test]
    public function aLineCarriesItsTypeReferenceGrossAndFee(): void
    {
        $line = $this->charge();

        self::assertSame(SettlementLineType::Charge, $line->type);
        self::assertTrue($line->reference->equals($this->ref()));
        self::assertTrue($line->gross->isEqualTo($this->gbp('100.00')));
        self::assertTrue($line->fee->isEqualTo($this->gbp('3.00')));
    }

    #[Test]
    public function aLineFeeMayBeZero(): void
    {
        self::assertTrue($this->charge(fee: '0.00')->fee->isZero());
    }

    #[Test]
    public function aRefundLineCarriesANegativeGross(): void
    {
        self::assertTrue($this->refund()->gross->isEqualTo($this->gbp('-50.00')));
    }

    #[Test]
    public function aRefundLineFeeMayBeNegativeWhenTheGatewayReturnsIt(): void
    {
        self::assertTrue($this->refund()->fee->isEqualTo($this->gbp('-1.50')));
    }

    #[Test]
    public function aRefundLineFeeMayBePositiveWhenTheGatewayChargesForTheRefund(): void
    {
        self::assertTrue($this->refund(fee: '0.30')->fee->isEqualTo($this->gbp('0.30')));
    }

    #[Test]
    public function aZeroGrossIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A charge settlement line gross has the wrong sign.');

        $this->charge(gross: '0.00', fee: '0.00');
    }

    #[Test]
    public function aNegativeGrossOnACreditingTypeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A charge settlement line gross has the wrong sign.');

        $this->charge(gross: '-1.00', fee: '0.00');
    }

    #[Test]
    public function aPositiveGrossOnADebitingTypeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A refund settlement line gross has the wrong sign.');

        $this->refund(gross: '50.00', fee: '0.00');
    }

    #[Test]
    public function aFeeInAnotherCurrencyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement line fee must share the gross currency.');

        new SettlementLine(SettlementLineType::Charge, $this->ref(), $this->gbp('10.00'), Money::of('1.00', 'EUR'));
    }

    #[Test]
    public function theNetIsGrossMinusFee(): void
    {
        self::assertTrue($this->charge()->net()->isEqualTo($this->gbp('97.00')));
    }

    #[Test]
    public function aRefundNetIsTheDebitLessTheFeeReturnedWithIt(): void
    {
        // -50.00 gross, -1.50 fee handed back: the payout drops by 48.50, not 50.00.
        self::assertTrue($this->refund()->net()->isEqualTo($this->gbp('-48.50')));
    }

    #[Test]
    public function aFeeExceedingGrossYieldsANegativeNet(): void
    {
        self::assertTrue($this->charge(gross: '1.00', fee: '1.50')->net()->isEqualTo($this->gbp('-0.50')));
    }

    #[Test]
    public function aLineSettlesTheAmountTheLedgerRecordedForTheSameGross(): void
    {
        self::assertTrue($this->charge()->settlesAmount($this->gbp('100.00')));
    }

    #[Test]
    public function aLineDoesNotSettleADifferentAmount(): void
    {
        self::assertFalse($this->charge(gross: '99.99')->settlesAmount($this->gbp('100.00')));
    }

    #[Test]
    public function aDebitingLineSettlesTheLedgerMagnitudeDespiteItsOwnSign(): void
    {
        // A ledger Refund Transaction carries +50.00: the ledger puts direction in
        // the type, the line puts it in its own type. Only the money is in question.
        self::assertTrue($this->refund()->settlesAmount($this->gbp('50.00')));
        self::assertFalse($this->refund()->settlesAmount($this->gbp('-50.00')));
    }

    #[Test]
    public function aLineDoesNotSettleTheSameNumberInAnotherCurrency(): void
    {
        self::assertFalse($this->charge()->settlesAmount(Money::of('100.00', 'EUR')));
    }

    #[Test]
    public function theFeeIsNotPartOfTheAmountALineSettles(): void
    {
        self::assertFalse($this->charge()->settlesAmount($this->gbp('97.00')));
    }

    #[Test]
    public function linesAreEqualOnlyWhenEveryFieldMatches(): void
    {
        $line = $this->charge();

        self::assertTrue($line->equals($this->charge()));
        self::assertFalse($line->equals(
            new SettlementLine(
                SettlementLineType::Charge,
                $this->ref('ch_2'),
                $this->gbp('100.00'),
                $this->gbp('3.00'),
            ),
        ));
        self::assertFalse($line->equals($this->charge(gross: '99.00')));
        self::assertFalse($line->equals($this->charge(fee: '2.00')));
    }

    #[Test]
    public function linesOfDifferentTypesAreNeverEqual(): void
    {
        $topUp = new SettlementLine(
            SettlementLineType::MerchantTopUp,
            $this->ref(),
            $this->gbp('100.00'),
            $this->gbp('3.00'),
        );

        self::assertFalse($this->charge()->equals($topUp));
        self::assertFalse($topUp->equals($this->charge()));
    }
}
