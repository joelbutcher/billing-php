<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ordering\LineCreditFit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LineCreditFit::class)]
final class LineCreditFitTest extends TestCase
{
    #[Test]
    public function aCreditWithinTheLineAndItsBucketsFits(): void
    {
        self::assertTrue(LineCreditFit::refusal(self::position(), self::gbp('40.00'), [self::tax(
            'VAT',
            '8.00',
        )])->isNone());
    }

    #[Test]
    public function aPartialCreditMayLeaveTaxInABucket(): void
    {
        self::assertTrue(LineCreditFit::refusal(self::position(), self::gbp('40.00'), [])->isNone());
    }

    #[Test]
    public function aCreditThatClearsTheLineWithAllItsTaxFits(): void
    {
        self::assertTrue(LineCreditFit::refusal(self::position(), self::gbp('100.00'), [self::tax(
            'VAT',
            '20.00',
        )])->isNone());
    }

    #[Test]
    public function aCreditInAnotherCurrencyIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit EUR against line line-1, which was charged in GBP.',
            self::position(),
            Money::of('10.00', 'EUR'),
            [],
        );
    }

    #[Test]
    public function aCreditOfNothingIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit 0.00 GBP: a credit must be strictly positive, and a negative one is a charge that '
            . 'belongs on its own document.',
            self::position(),
            self::gbp('0.00'),
            [],
        );
    }

    #[Test]
    public function aCreditOverTheRemainingNetIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit 70.01 GBP against line line-1: that is more than the 70.00 GBP still creditable on it.',
            self::position(creditedNet: '30.00'),
            self::gbp('70.01'),
            [],
        );
    }

    #[Test]
    public function aCodeNamedTwiceIsRefused(): void
    {
        self::assertRefusal(
            "Tax code VAT is credited twice on one credit line; a credit's tax is totalled by code.",
            self::position(),
            self::gbp('10.00'),
            [self::tax('VAT', '1.00'), self::tax('VAT', '1.00')],
        );
    }

    #[Test]
    public function aCodeTheLineNeverBoreIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit tax under LEVY against line line-1: the line bore no tax under it.',
            self::position(),
            self::gbp('10.00'),
            [self::tax('LEVY', '1.00')],
        );
    }

    #[Test]
    public function taxInAnotherCurrencyIsRefused(): void
    {
        self::assertRefusal(
            'The credited tax currency must match the order currency GBP.',
            self::position(),
            self::gbp('10.00'),
            [new TaxTotal('VAT', Money::of('1.00', 'EUR'))],
        );
    }

    #[Test]
    public function negativeTaxIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit -1.00 GBP of tax under VAT: credited tax must be zero or positive.',
            self::position(),
            self::gbp('10.00'),
            [self::tax('VAT', '-1.00')],
        );
    }

    #[Test]
    public function taxOverItsBucketIsRefused(): void
    {
        self::assertRefusal(
            'Cannot credit 5.01 GBP of tax under VAT against line line-1: that is more than the 5.00 GBP still '
            . 'creditable under it.',
            self::position(creditedTax: '15.00'),
            self::gbp('10.00'),
            [self::tax('VAT', '5.01')],
        );
    }

    #[Test]
    public function taxEqualToItsBucketFits(): void
    {
        self::assertTrue(LineCreditFit::refusal(self::position(creditedTax: '15.00'), self::gbp('10.00'), [self::tax(
            'VAT',
            '5.00',
        )])->isNone());
    }

    #[Test]
    public function aClearingCreditThatLeavesTaxIsRefused(): void
    {
        self::assertRefusal(
            'Crediting the rest of line line-1 would leave 0.01 GBP of tax under VAT uncredited; a credit that '
            . 'clears the line must clear each of its tax buckets.',
            self::position(),
            self::gbp('100.00'),
            [self::tax('VAT', '19.99')],
        );
    }

    #[Test]
    public function aClearingCreditThatLeavesOutACodeIsRefused(): void
    {
        self::assertRefusal(
            'Crediting the rest of line line-1 would leave 20.00 GBP of tax under VAT uncredited; a credit that '
            . 'clears the line must clear each of its tax buckets.',
            self::position(),
            self::gbp('100.00'),
            [],
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function assertRefusal(string $expected, CreditableLine $position, Money $net, array $taxes): void
    {
        self::assertSame($expected, LineCreditFit::refusal($position, $net, $taxes)->expect('a refusal'));
    }

    private static function position(string $creditedNet = '0.00', string $creditedTax = '0.00'): CreditableLine
    {
        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(1_750_000_000)),
            self::gbp('100.00'),
            self::gbp($creditedNet),
            [new CreditableTax('VAT', self::gbp('20.00'), self::gbp($creditedTax))],
        );
    }

    private static function tax(string $code, string $amount): TaxTotal
    {
        return new TaxTotal($code, self::gbp($amount));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
