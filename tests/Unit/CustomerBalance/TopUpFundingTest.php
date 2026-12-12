<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Core\CustomerBalance\TopUpFunding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TopUpFunding::class)]
final class TopUpFundingTest extends TestCase
{
    #[Test]
    public function aTopUpCanBeWithdrawnUpToWhatItFunded(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'));

        self::assertEquals(self::gbp('20.00'), $topUp->withdrawable(self::gbp('0.00')));
    }

    #[Test]
    public function earlierWithdrawalsComeOffWhatIsLeft(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'));

        self::assertEquals(self::gbp('5.00'), $topUp->withdrawable(self::gbp('15.00')));
    }

    #[Test]
    public function aSecondCreditFromTheSameChargeAddsToWhatItFunded(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'))->credited(self::gbp('5.00'));

        self::assertEquals(self::gbp('25.00'), $topUp->funded);
        self::assertEquals(self::gbp('25.00'), $topUp->withdrawable(self::gbp('0.00')));
    }

    #[Test]
    public function aChargebackTakesWhatTheCardGotBackOffWhatCanBeWithdrawn(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'))->afterChargeback(self::gbp('8.00'));

        self::assertEquals(self::gbp('8.00'), $topUp->chargedBack);
        self::assertEquals(self::gbp('12.00'), $topUp->withdrawable(self::gbp('0.00')));
        self::assertEquals(self::gbp('2.00'), $topUp->withdrawable(self::gbp('10.00')));
    }

    #[Test]
    public function aWonDisputeGivesTheTopUpBack(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'))->afterChargeback(self::gbp('8.00'))->afterRestoration(self::gbp(
            '8.00',
        ));

        self::assertEquals(self::gbp('0.00'), $topUp->chargedBack);
        self::assertEquals(self::gbp('20.00'), $topUp->withdrawable(self::gbp('0.00')));
    }

    #[Test]
    public function nothingIsWithdrawableOnceTheTopUpIsUsedUp(): void
    {
        $topUp = TopUpFunding::of(self::gbp('20.00'))->afterChargeback(self::gbp('20.00'));

        self::assertEquals(self::gbp('0.00'), $topUp->withdrawable(self::gbp('0.00')));
        self::assertEquals(self::gbp('0.00'), $topUp->withdrawable(self::gbp('5.00')));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
