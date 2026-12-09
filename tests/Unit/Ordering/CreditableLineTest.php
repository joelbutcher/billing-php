<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditableLine::class)]
#[CoversClass(CreditableTax::class)]
final class CreditableLineTest extends TestCase
{
    #[Test]
    public function itReportsWhatIsLeftToCredit(): void
    {
        $position = $this->position(charged: '100.00', credited: '30.00');

        self::assertTrue(Money::of('70.00', 'GBP')->isEqualTo($position->remainingNet()));
    }

    #[Test]
    public function itPermitsACreditWithinTheRemainder(): void
    {
        $position = $this->position(charged: '100.00', credited: '30.00');

        self::assertTrue($position->permits(Money::of('70.00', 'GBP')));
        self::assertFalse($position->permits(Money::of('70.01', 'GBP')));
    }

    #[Test]
    public function aCreditOfNothingIsNotACredit(): void
    {
        $position = $this->position(charged: '100.00', credited: '0.00');

        self::assertFalse($position->permits(Money::of('0.00', 'GBP')));
    }

    #[Test]
    public function aNegativeCreditIsAChargeAndIsNotPermitted(): void
    {
        $position = $this->position(charged: '100.00', credited: '0.00');

        self::assertFalse($position->permits(Money::of('-10.00', 'GBP')));
    }

    #[Test]
    public function aCreditInAnotherCurrencyIsNotPermitted(): void
    {
        $position = $this->position(charged: '100.00', credited: '0.00');

        self::assertFalse($position->permits(Money::of('10.00', 'EUR')));
    }

    #[Test]
    public function itRejectsAPositionCreditedBeyondWhatWasCharged(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable line is already credited beyond what it was charged.');

        $this->position(charged: '100.00', credited: '100.01');
    }

    #[Test]
    public function itRejectsANegativeAlreadyCreditedNet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable line cannot have a negative already-credited net.');

        $this->position(charged: '100.00', credited: '-1.00');
    }

    #[Test]
    public function itRejectsATaxBucketCreditedBeyondWhatWasCharged(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax bucket VAT_STD is already credited beyond what it was charged.');

        new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'), [new CreditableTax(
            'VAT_STD',
            Money::of('20.00', 'GBP'),
            Money::of('20.01', 'GBP'),
        )]);
    }

    #[Test]
    public function itRejectsTwoBucketsOfTheSameTaxCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax code VAT_STD appears twice on one creditable line.');

        new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'), [
            new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of('0.00', 'GBP')),
            new CreditableTax('VAT_STD', Money::of('5.00', 'GBP'), Money::of('0.00', 'GBP')),
        ]);
    }

    #[Test]
    public function itRejectsATaxBucketInAnotherCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable tax bucket must share the line currency.');

        new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'), [new CreditableTax(
            'VAT_STD',
            Money::of('20.00', 'EUR'),
            Money::of('0.00', 'EUR'),
        )]);
    }

    #[Test]
    public function itRejectsANegativeChargedAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable line cannot have been charged a negative net.');

        $this->position(charged: '-1.00', credited: '0.00');
    }

    #[Test]
    public function aCreditThatDoesNotExhaustTheLineTakesItsProportionOfTax(): void
    {
        // 20.00 of tax on 100.00 of net; 25.00 credited is a quarter of it.
        $position = $this->position(charged: '100.00', credited: '0.00');

        $taxes = $position->taxFor(Money::of('25.00', 'GBP'));

        self::assertCount(1, $taxes);
        self::assertSame('VAT_STD', $taxes[0]->code);
        self::assertTrue(Money::of('5.00', 'GBP')->isEqualTo($taxes[0]->amount));
    }

    #[Test]
    public function aShareLandingExactlyOnAHalfPennyRoundsUpOnce(): void
    {
        // 5% VAT on a 3.00 line is 0.15. Crediting 0.10 of the net is a thirtieth of it, so
        // the tax share is exactly 0.005, which HALF_UP files as 0.01. Rounding the fraction
        // before applying it (0.033333333333) lands a hair under the half and files 0.00.
        $position = new CreditableLine(self::origin(), Money::of('3.00', 'GBP'), Money::of('0.00', 'GBP'), [
            new CreditableTax('VAT_RED', Money::of('0.15', 'GBP'), Money::of('0.00', 'GBP')),
        ]);

        self::assertTrue(Money::of('0.01', 'GBP')->isEqualTo($position->taxFor(Money::of('0.10', 'GBP'))[0]->amount));
    }

    #[Test]
    public function aHalfPennyShareRoundsUpWhicheverWayItsFractionRepeats(): void
    {
        // 0.07 of tax on 14.00 of net. Crediting 3.00 is exactly 0.015 of tax, and crediting
        // 5.00 exactly 0.025: HALF_UP files 0.02 and 0.03. 3/14 and 5/14 repeat, and a
        // fraction cut short at a fixed number of places errs on a different side for each
        // depending on where the cut falls, so only exact arithmetic files both correctly.
        $position = new CreditableLine(self::origin(), Money::of('14.00', 'GBP'), Money::of('0.00', 'GBP'), [
            new CreditableTax('LEVY', Money::of('0.07', 'GBP'), Money::of('0.00', 'GBP')),
        ]);

        self::assertTrue(Money::of('0.02', 'GBP')->isEqualTo($position->taxFor(Money::of('3.00', 'GBP'))[0]->amount));
        self::assertTrue(Money::of('0.03', 'GBP')->isEqualTo($position->taxFor(Money::of('5.00', 'GBP'))[0]->amount));
    }

    #[Test]
    public function theCreditThatExhaustsTheLineAbsorbsTheRoundingRemainder(): void
    {
        // Three credits of a third each: 6.67 + 6.67 would leave 6.66, not 6.67.
        // The last one takes what is actually left so the buckets close exactly.
        $first = $this->position(charged: '100.00', credited: '0.00');
        $firstTax = $first->taxFor(Money::of('33.33', 'GBP'))[0]->amount;

        $second = $this->position(charged: '100.00', credited: '33.33', creditedTax: '6.67');
        $secondTax = $second->taxFor(Money::of('33.33', 'GBP'))[0]->amount;

        $third = $this->position(charged: '100.00', credited: '66.66', creditedTax: '13.34');
        $thirdTax = $third->taxFor(Money::of('33.34', 'GBP'))[0]->amount;

        self::assertTrue(Money::of('6.67', 'GBP')->isEqualTo($firstTax));
        self::assertTrue(Money::of('6.67', 'GBP')->isEqualTo($secondTax));
        self::assertTrue(Money::of('6.66', 'GBP')->isEqualTo($thirdTax), 'the last credit absorbs the remainder');

        $total = $firstTax->plus($secondTax)->plus($thirdTax);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($total), 'the tax bucket closes exactly');
    }

    #[Test]
    public function threeEqualThirdsNeverOvercreditABucketEvenWithoutAnExhaustingStep(): void
    {
        // 33.33 three times sums to 99.99, not 100.00 net — none of these three
        // steps exhausts the *net*, so all three take the proportional path and
        // each rounds HALF_UP to 6.67. Uncapped, that is 20.01 of tax recorded
        // against a 20.00 charge after only the third step, before the line's
        // last penny of net is ever asked for — and the position that records it
        // would then refuse to construct. The bucket's own remainder caps the
        // third step at 6.66 instead.
        $first = $this->position(charged: '100.00', credited: '0.00');
        $firstTax = $first->taxFor(Money::of('33.33', 'GBP'))[0]->amount;

        $second = $this->position(charged: '100.00', credited: '33.33', creditedTax: '6.67');
        $secondTax = $second->taxFor(Money::of('33.33', 'GBP'))[0]->amount;

        $third = $this->position(charged: '100.00', credited: '66.66', creditedTax: '13.34');
        $thirdTax = $third->taxFor(Money::of('33.33', 'GBP'))[0]->amount;

        self::assertTrue(Money::of('6.67', 'GBP')->isEqualTo($firstTax));
        self::assertTrue(Money::of('6.67', 'GBP')->isEqualTo($secondTax));
        self::assertTrue(Money::of('6.66', 'GBP')->isEqualTo($thirdTax), 'the bucket remainder caps the third credit');

        $total = $firstTax->plus($secondTax)->plus($thirdTax);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($total), 'the tax bucket never exceeds what was charged');
    }

    #[Test]
    public function taxBucketsDoNotShareCapacity(): void
    {
        // VAT at 12% and a levy at 5% on the same line: crediting half the net
        // credits half of each bucket, never one out of the other's capacity.
        $position = new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'), [
            new CreditableTax('VAT', Money::of('12.00', 'GBP'), Money::of('0.00', 'GBP')),
            new CreditableTax('LEVY', Money::of('5.00', 'GBP'), Money::of('0.00', 'GBP')),
        ]);

        $taxes = $position->taxFor(Money::of('50.00', 'GBP'));

        self::assertCount(2, $taxes);
        self::assertTrue(Money::of('6.00', 'GBP')->isEqualTo($taxes[0]->amount));
        self::assertTrue(Money::of('2.50', 'GBP')->isEqualTo($taxes[1]->amount));
    }

    #[Test]
    public function aLineChargedWithNoTaxCreditsNoTax(): void
    {
        $position = new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'), []);

        self::assertSame([], $position->taxFor(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function itRejectsACreditedNetInAnotherCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable line\'s charged and credited nets must share a currency.');

        new CreditableLine(self::origin(), Money::of('100.00', 'GBP'), Money::of('10.00', 'EUR'), []);
    }

    #[Test]
    public function itRejectsAnEmptyTaxCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A creditable tax code cannot be empty.');

        new CreditableTax('', Money::of('20.00', 'GBP'), Money::of('0.00', 'GBP'));
    }

    #[Test]
    public function itRejectsATaxBucketChargedANegativeAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A tax bucket cannot have been charged a negative amount.');

        new CreditableTax('VAT_STD', Money::of('-1.00', 'GBP'), Money::of('0.00', 'GBP'));
    }

    #[Test]
    public function itRejectsATaxBucketWithANegativeAlreadyCreditedAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax bucket VAT_STD cannot have a negative already-credited amount.');

        new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of('-1.00', 'GBP'));
    }

    #[Test]
    public function itRejectsATaxBucketWhoseCreditedAmountIsInAnotherCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A tax bucket\'s charged and credited amounts must share a currency.');

        new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of('0.00', 'EUR'));
    }

    #[Test]
    public function aTaxBucketReportsWhatIsLeftInIt(): void
    {
        $bucket = new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of('7.50', 'GBP'));

        self::assertTrue(Money::of('12.50', 'GBP')->isEqualTo($bucket->remaining()));
    }

    #[Test]
    public function aLineChargedNothingNetApportionsNoTax(): void
    {
        // No net means no rate to recover, so a partial credit against it can
        // only be zero — there is nothing for the tax to be a proportion of.
        $position = new CreditableLine(
            self::origin(),
            Money::of('0.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            [new CreditableTax('VAT_STD', Money::of('0.00', 'GBP'), Money::of('0.00', 'GBP'))],
        );

        $taxes = $position->taxFor(Money::of('5.00', 'GBP'));

        self::assertTrue(Money::of('0.00', 'GBP')->isEqualTo($taxes[0]->amount));
    }

    private static function origin(): CreditedLine
    {
        return new CreditedLine(
            OrderId::fromString('order-1'),
            LineId::fromString('line-1'),
            Instant::of(1_700_000_000),
        );
    }

    /**
     * @param non-empty-string $charged
     * @param non-empty-string $credited
     */
    private function position(string $charged, string $credited, string $creditedTax = '0.00'): CreditableLine
    {
        return new CreditableLine(
            self::origin(),
            Money::of($charged, 'GBP'),
            Money::of($credited, 'GBP'),
            [new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of($creditedTax, 'GBP'))],
        );
    }
}
