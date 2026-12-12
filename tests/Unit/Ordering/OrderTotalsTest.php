<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderTotals::class)]
final class OrderTotalsTest extends TestCase
{
    #[Test]
    public function anUntaxedOrderIsEntirelyNet(): void
    {
        $totals = new OrderTotals(Money::of('90.00', 'GBP'), []);

        self::assertTrue(Money::zero('GBP')->isEqualTo($totals->taxTotal()));
        self::assertTrue(Money::of('90.00', 'GBP')->isEqualTo($totals->netOfTax()));
    }

    #[Test]
    public function taxTotalSumsEveryCode(): void
    {
        $totals = new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]);

        self::assertTrue(Money::of('26.00', 'GBP')->isEqualTo($totals->taxTotal()));
    }

    #[Test]
    public function netOfTaxIsTheAmountDueLessEveryTax(): void
    {
        $totals = new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]);

        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($totals->netOfTax()));
    }

    #[Test]
    public function itRejectsATaxInADifferentCurrencyFromTheAmountDue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order tax total must share the order currency.');

        new OrderTotals(Money::of('120.00', 'GBP'), [new TaxTotal('VAT_STD', Money::of('20.00', 'EUR'))]);
    }

    #[Test]
    public function itRejectsTheSameCodeTwiceBecauseTheLedgerPostsOneLinePerCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Order tax code VAT_STD is totalled twice; totals must be aggregated by code.');

        new OrderTotals(Money::of('140.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]);
    }

    #[Test]
    public function itPermitsANegativeAmountDueSoTheAggregateCanRejectIt(): void
    {
        // OrderPricing reports raw arithmetic; the refusal lives in the policy,
        // not here. A value object that refused would move the refusal off the
        // aggregate and out of the scenario that proves it.
        $totals = new OrderTotals(Money::of('-15.00', 'GBP'), []);

        self::assertTrue($totals->netOfTax()->isNegative());
    }
}
