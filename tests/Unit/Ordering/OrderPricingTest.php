<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Core\Ordering\OrderPricing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversClass(OrderPricing::class)]
final class OrderPricingTest extends TestCase
{
    #[Test]
    public function amountDueOfASingleLineWithNoDiscountsIsThatLineTotal(): void
    {
        $totals = OrderPricing::amountDue([$this->line('42.00')], []);

        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo($totals->amountDue));
    }

    #[Test]
    public function amountDueSumsEveryLineTotal(): void
    {
        $totals = OrderPricing::amountDue([$this->line('42.00'), $this->line('8.00'), $this->line('10.00')], []);

        self::assertTrue(Money::of('60.00', 'GBP')->isEqualTo($totals->amountDue));
    }

    #[Test]
    public function amountDueSubtractsEveryOrderLevelDiscount(): void
    {
        $totals = OrderPricing::amountDue([$this->line('100.00')], [$this->discount('10.00'), $this->discount('5.00')]);

        self::assertTrue(Money::of('85.00', 'GBP')->isEqualTo($totals->amountDue));
    }

    #[Test]
    public function nettedProrationLinesResolveToAPositiveDue(): void
    {
        // Recurring-invoice shape: a negative credit line netted against a charge line.
        $totals = OrderPricing::amountDue([$this->line('-15.00'), $this->line('50.00')], []);

        self::assertTrue(Money::of('35.00', 'GBP')->isEqualTo($totals->amountDue));
    }

    #[Test]
    public function amountDueCanBeZero(): void
    {
        $totals = OrderPricing::amountDue([$this->line('10.00')], [$this->discount('10.00')]);

        self::assertTrue($totals->amountDue->isZero());
    }

    #[Test]
    public function amountDueReportsTheRawNegativeArithmeticSoTheAggregateCanRejectIt(): void
    {
        $totals = OrderPricing::amountDue([$this->line('-20.00'), $this->line('5.00')], []);

        self::assertTrue($totals->amountDue->isNegative());
        self::assertTrue(Money::of('-15.00', 'GBP')->isEqualTo($totals->amountDue));
    }

    #[Test]
    public function amountDueRejectsAnOrderWithNoLines(): void
    {
        $this->expectException(InvalidArgumentException::class);

        OrderPricing::amountDue([], []);
    }

    // --- tax ---

    #[Test]
    public function anUntaxedOrderTotalsToNoTaxAtAll(): void
    {
        $totals = OrderPricing::amountDue([$this->line('42.00')], []);

        self::assertSame([], $totals->taxes);
    }

    #[Test]
    public function exclusiveTaxSitsOnTopOfTheNetAndIsTotalledSeparately(): void
    {
        $totals = OrderPricing::amountDue([$this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00')], []);

        self::assertTrue(Money::of('120.00', 'GBP')->isEqualTo($totals->amountDue));
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($totals->netOfTax()));
        self::assertCount(1, $totals->taxes);
        self::assertSame('VAT_STD', $totals->taxes[0]->code);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($totals->taxes[0]->amount));
    }

    #[Test]
    public function inclusiveTaxIsCarvedOutOfTheLineTotalRatherThanAddedToIt(): void
    {
        $line = new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Widget',
            1,
            Money::of('120.00', 'GBP'),
            [],
            [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('20.00', 'GBP'))],
            Money::of('120.00', 'GBP'),
        );

        $totals = OrderPricing::amountDue([$line], []);

        self::assertTrue(Money::of('120.00', 'GBP')->isEqualTo($totals->amountDue));
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($totals->netOfTax()));
    }

    #[Test]
    public function taxIsTotalledPerCodeAcrossEveryLine(): void
    {
        $totals = OrderPricing::amountDue([
            $this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00'),
            $this->taxedLine('60.00', '50.00', 'VAT_STD', '10.00'),
            $this->taxedLine('105.00', '100.00', 'VAT_RED', '5.00'),
        ], []);

        self::assertCount(2, $totals->taxes, 'Two distinct codes, however many lines bore them.');
        self::assertSame('VAT_STD', $totals->taxes[0]->code);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($totals->taxes[0]->amount));
        self::assertSame('VAT_RED', $totals->taxes[1]->code);
        self::assertTrue(Money::of('5.00', 'GBP')->isEqualTo($totals->taxes[1]->amount));
    }

    #[Test]
    public function aNumericTaxCodeIsTotalledAndReportedAsTheStringItWas(): void
    {
        // Tax engines commonly key rates by number ("20", "5"). PHP turns a numeric-string
        // array key into an int, so totalling by code must hand the code back as a string —
        // a TaxTotal, and every event payload built from it, carries the code as written.
        $totals = OrderPricing::amountDue([
            $this->taxedLine('120.00', '100.00', '20', '20.00'),
            $this->taxedLine('60.00', '50.00', '20', '10.00'),
        ], []);

        self::assertCount(1, $totals->taxes);
        self::assertSame('20', $totals->taxes[0]->code);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($totals->taxes[0]->amount));
    }

    #[Test]
    public function anOrderLevelDiscountReducesTheNetAndNeverTheTax(): void
    {
        // The documented decision: the core never recomputes tax, so a discount
        // comes off revenue alone. See OrderPricing's class docblock.
        $totals = OrderPricing::amountDue([$this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00')], [$this->discount(
            '10.00',
        )]);

        self::assertTrue(Money::of('110.00', 'GBP')->isEqualTo($totals->amountDue));
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($totals->taxTotal()), 'The tax is untouched.');
        self::assertTrue(Money::of('90.00', 'GBP')->isEqualTo($totals->netOfTax()), 'The discount fell on the net.');
    }

    #[Test]
    public function taxTotalsAreReportedEvenWhenTheyStrandTheNetBelowZero(): void
    {
        $totals = OrderPricing::amountDue([$this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00')], [$this->discount(
            '110.00',
        )]);

        self::assertTrue(Money::of('10.00', 'GBP')->isEqualTo($totals->amountDue));
        self::assertTrue($totals->netOfTax()->isNegative(), 'Reported raw; the assertion below is what refuses it.');
    }

    #[Test]
    public function aDiscountMayNotReduceTheAmountDueBelowItsTax(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'An order discount cannot reduce the amount due below its tax; restate the tax lines instead.',
        );

        OrderPricing::assertTaxDoesNotExceedTheAmountDue(new OrderTotals(Money::of('10.00', 'GBP'), [
            $this->taxTotal('VAT_STD', '20.00'),
        ]));
    }

    #[Test]
    public function taxExactlyEqualToTheAmountDueIsAllowed(): void
    {
        // A fully inclusive-taxed line nets to zero revenue. Odd, but arithmetically
        // whole: nothing is owed to income and the whole total is owed to the
        // authority. Only a *negative* net is incoherent.
        OrderPricing::assertTaxDoesNotExceedTheAmountDue(new OrderTotals(Money::of('20.00', 'GBP'), [
            $this->taxTotal('VAT_STD', '20.00'),
        ]));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aDiscountEqualToTheChargesNetIsAllowed(): void
    {
        $this->expectNotToPerformAssertions();

        OrderPricing::assertDiscountsWithinCharges([$this->taxedLine('12.00', '10.00', 'TAX', '2.00')], [
            $this->discount('10.00'),
        ]);
    }

    #[Test]
    public function aDiscountOnePennyOverTheChargesNetIsRefused(): void
    {
        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges([$this->taxedLine('12.00', '10.00', 'TAX', '2.00')], [
            $this->discount('10.01'),
        ]);
    }

    #[Test]
    public function theAllowanceIsTheNetOfTaxNotTheGross(): void
    {
        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges([$this->inclusiveLine('10.00', 'TAX', '1.67')], [
            $this->discount('10.00'),
        ]);
    }

    #[Test]
    public function creditLinesAddNothingToTheAllowance(): void
    {
        $lines = [$this->line('-45.00'), $this->line('15.00')];

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('15.00')]);

        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('15.01')]);
    }

    #[Test]
    public function aDocumentOfOnlyCreditLinesRefusesAnyDiscount(): void
    {
        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges([$this->line('-45.00')], [$this->discount('0.01')]);
    }

    #[Test]
    public function discountsAreSummed(): void
    {
        $lines = [$this->line('10.00')];

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('6.00'), $this->discount('4.00')]);

        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('6.00'), $this->discount('4.01')]);
    }

    #[Test]
    public function aChargeLineAllowsNoMoreDiscountThanItTotals(): void
    {
        // 120.00 net carrying -20.00 of tax totals 100.00. Allowing its whole net would
        // let a 120.00 discount place the order at -20.00, which nets to customer credit.
        $lines = [$this->taxedLine('100.00', '120.00', 'ADJ', '-20.00')];

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('100.00')]);

        $this->expectRefusedDiscount();

        OrderPricing::assertDiscountsWithinCharges($lines, [$this->discount('100.01')]);
    }

    #[Test]
    public function anOrderWithNoDiscountsPasses(): void
    {
        $this->expectNotToPerformAssertions();

        OrderPricing::assertDiscountsWithinCharges([$this->line('-45.00')], []);
    }

    private function expectRefusedDiscount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A discount cannot exceed the charges it discounts; it is never customer credit.',
        );
    }

    private function inclusiveLine(string $gross, string $code, string $tax): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-inclusive-' . $gross),
            None(),
            'Widget',
            1,
            Money::of($gross, 'GBP'),
            [],
            [new TaxLine($code, $code, TaxTreatment::Inclusive, Money::of($tax, 'GBP'))],
            Money::of($gross, 'GBP'),
        );
    }

    private function taxTotal(string $code, string $amount): TaxTotal
    {
        return new TaxTotal($code, Money::of($amount, 'GBP'));
    }

    private function line(string $total): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Widget',
            1,
            Money::of($total, 'GBP'),
            [],
            [],
            Money::of($total, 'GBP'),
        );
    }

    private function taxedLine(string $total, string $net, string $code, string $tax): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-' . $code . '-' . $net),
            None(),
            'Widget',
            1,
            Money::of($net, 'GBP'),
            [],
            [new TaxLine($code, $code, TaxTreatment::Exclusive, Money::of($tax, 'GBP'))],
            Money::of($total, 'GBP'),
        );
    }

    private function discount(string $amount): DiscountSnapshot
    {
        return new DiscountSnapshot(None(), 'Discount', DiscountKind::Fixed, Money::of($amount, 'GBP'));
    }
}
