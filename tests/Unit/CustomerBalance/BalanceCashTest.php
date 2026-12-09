<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Core\CustomerBalance\BalanceCash;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceCash::class)]
final class BalanceCashTest extends TestCase
{
    #[Test]
    public function aBalanceStartsWithNoCash(): void
    {
        self::assertEquals(self::gbp('0.00'), BalanceCash::zero(Currency::of('GBP'))->held);
    }

    #[Test]
    public function aCashTopUpAddsCash(): void
    {
        self::assertEquals(self::gbp('20.00'), self::cash('15.00')->plus(self::gbp('5.00'))->held);
    }

    #[Test]
    public function spendingDrawsOnOtherCreditBeforeCash(): void
    {
        // £30 available, £20 of it cash: a £10 spend comes out of the £10 goodwill.
        self::assertEquals(self::gbp('0.00'), self::cash('20.00')->drawnBy(self::gbp('10.00'), self::gbp('30.00')));
    }

    #[Test]
    public function aSpendWellInsideTheOtherCreditDrawsNoCash(): void
    {
        self::assertEquals(self::gbp('0.00'), self::cash('20.00')->drawnBy(self::gbp('10.00'), self::gbp('40.00')));
    }

    #[Test]
    public function spendingBeyondTheOtherCreditDrawsOnCash(): void
    {
        self::assertEquals(self::gbp('5.00'), self::cash('20.00')->drawnBy(self::gbp('15.00'), self::gbp('30.00')));
    }

    #[Test]
    public function spendingOnlyCashDrawsOnlyCash(): void
    {
        self::assertEquals(self::gbp('15.00'), self::cash('20.00')->drawnBy(self::gbp('15.00'), self::gbp('20.00')));
    }

    #[Test]
    public function noSpendDrawsMoreCashThanIsHeld(): void
    {
        self::assertEquals(self::gbp('20.00'), self::cash('20.00')->drawnBy(self::gbp('40.00'), self::gbp('20.00')));
    }

    #[Test]
    public function takingCashBackDrawsOnCashFirst(): void
    {
        self::assertEquals(self::gbp('15.00'), self::cash('20.00')->takenFirst(self::gbp('15.00')));
        self::assertEquals(self::gbp('20.00'), self::cash('20.00')->takenFirst(self::gbp('25.00')));
    }

    #[Test]
    public function drawnCashLeavesTheBalanceAndReturnedCashComesBack(): void
    {
        self::assertEquals(self::gbp('12.00'), self::cash('20.00')->minus(self::gbp('8.00'))->held);
        self::assertEquals(self::gbp('28.00'), self::cash('20.00')->plus(self::gbp('8.00'))->held);
    }

    #[Test]
    public function aReversalReturnsNoMoreCashThanItsOrderDrew(): void
    {
        self::assertEquals(self::gbp('20.00'), self::cash('0.00')->returnedBy(self::gbp('30.00'), self::gbp('20.00')));
        self::assertEquals(self::gbp('10.00'), self::cash('0.00')->returnedBy(self::gbp('10.00'), self::gbp('20.00')));
        self::assertEquals(self::gbp('20.00'), self::cash('0.00')->returnedBy(self::gbp('20.00'), self::gbp('20.00')));
    }

    #[Test]
    public function aTopUpsOwnChargebackTakesCashFirst(): void
    {
        // £30 available, £20 of it cash: the card takes back its own cash.
        self::assertEquals(
            self::gbp('15.00'),
            self::cash('20.00')->recoveredBy(self::gbp('15.00'), self::gbp('30.00'), ownTopUp: true),
        );
    }

    #[Test]
    public function anyOtherChargebackIsSpentLikeADebit(): void
    {
        self::assertEquals(
            self::gbp('5.00'),
            self::cash('20.00')->recoveredBy(self::gbp('15.00'), self::gbp('30.00'), ownTopUp: false),
        );
    }

    private static function cash(string $held): BalanceCash
    {
        return BalanceCash::zero(Currency::of('GBP'))->plus(self::gbp($held));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
