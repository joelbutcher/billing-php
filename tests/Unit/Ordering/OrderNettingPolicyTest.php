<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ordering\OrderNettingPolicy;
use JoelButcher\Billing\Core\Ordering\PlacementPricing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderNettingPolicy::class)]
#[CoversClass(PlacementPricing::class)]
final class OrderNettingPolicyTest extends TestCase
{
    #[Test]
    #[DataProvider('everyOrigin')]
    public function aPositiveNetIsTheAmountDueWithNoCreditForEveryOrigin(OrderOrigin $origin): void
    {
        $totals = new OrderTotals(self::gbp('36.00'), [new TaxTotal('VAT_STD', self::gbp('6.00'))]);

        $pricing = OrderNettingPolicy::split($origin, $totals);

        self::assertSame($totals, $pricing->totals, 'A non-negative document is frozen exactly as priced.');
        self::assertTrue(self::gbp('0.00')->isEqualTo($pricing->creditExcess->amountDue));
        self::assertSame([], $pricing->creditExcess->taxes);
        self::assertFalse($pricing->netsToCredit());
    }

    #[Test]
    #[DataProvider('everyOrigin')]
    public function aNetOfExactlyZeroIsPlaceableAndRaisesNoCredit(OrderOrigin $origin): void
    {
        // The boundary: nothing is owed and nothing is owed back. Refusing here would
        // reject a legitimate fully-credited invoice; crediting here would invent money.
        $totals = new OrderTotals(self::gbp('0.00'), [new TaxTotal('VAT_STD', self::gbp('0.00'))]);

        $pricing = OrderNettingPolicy::split($origin, $totals);

        self::assertSame($totals, $pricing->totals);
        self::assertFalse($pricing->netsToCredit());
    }

    /** @return iterable<string, array{OrderOrigin}> */
    public static function everyOrigin(): iterable
    {
        foreach (OrderOrigin::cases() as $origin) {
            yield $origin->value => [$origin];
        }
    }

    #[Test]
    #[DataProvider('correctiveOrigins')]
    public function aCorrectiveDocumentThatNetsBelowZeroPlacesAtZeroAndRaisesTheExcessAsCredit(
        OrderOrigin $origin,
    ): void {
        $pricing = OrderNettingPolicy::split($origin, new OrderTotals(self::gbp('-12.00'), []));

        self::assertTrue(self::gbp('0.00')->isEqualTo($pricing->totals->amountDue));
        self::assertSame([], $pricing->totals->taxes);
        self::assertTrue(self::gbp('12.00')->isEqualTo($pricing->creditExcess->amountDue));
        self::assertSame([], $pricing->creditExcess->taxes);
        self::assertTrue($pricing->netsToCredit());
    }

    /** @return iterable<string, array{OrderOrigin}> */
    public static function correctiveOrigins(): iterable
    {
        yield 'recurring invoice' => [OrderOrigin::RecurringInvoice];
        yield 'adjustment' => [OrderOrigin::Adjustment];
        yield 'credit note' => [OrderOrigin::CreditNote];
    }

    #[Test]
    public function theCreditCarriesEveryCodeOfTheDocumentNegatedInTheOrderTheyArrived(): void
    {
        // A taxed return: 120.00 gross under two codes. The zero placement keeps
        // none of the tax; the credit carries all of it as relief, so nothing priced
        // is lost at the zero boundary.
        $pricing = OrderNettingPolicy::split(OrderOrigin::CreditNote, new OrderTotals(self::gbp('-126.00'), [
            new TaxTotal('VAT_STD', self::gbp('-20.00')),
            new TaxTotal('VAT_RED', self::gbp('-6.00')),
        ]));

        self::assertSame([], $pricing->totals->taxes, 'A zero obligation supplies nothing taxable.');
        self::assertSame(
            [
                ['VAT_STD', 'GBP 20.00'],
                ['VAT_RED', 'GBP 6.00'],
            ],
            self::taxes($pricing->creditExcess),
        );
        self::assertSame('GBP 126.00', (string) $pricing->creditExcess->amountDue);
        self::assertSame('GBP 100.00', (string) $pricing->creditExcess->netOfTax());
    }

    #[Test]
    public function aChargeLinesTaxTheCreditOutweighedStaysOwedOnTheCredit(): void
    {
        // 36.00 charge carrying 6.00 of output tax, against an untaxed 42.00 credit:
        // the customer is owed 6.00, and the 6.00 of tax on the charge is still owed
        // to the authority — so on the credit it is negative, tax to raise, not relieve.
        $pricing = OrderNettingPolicy::split(OrderOrigin::RecurringInvoice, new OrderTotals(self::gbp('-6.00'), [
            new TaxTotal('VAT_STD', self::gbp('6.00')),
            new TaxTotal('VAT_ZERO', self::gbp('0.00')),
        ]));

        self::assertSame(
            [
                ['VAT_STD',  'GBP -6.00'],
                ['VAT_ZERO', 'GBP 0.00'],
            ],
            self::taxes($pricing->creditExcess),
        );
        self::assertSame('GBP 6.00', (string) $pricing->creditExcess->amountDue);
        self::assertSame('GBP 12.00', (string) $pricing->creditExcess->netOfTax());
    }

    #[Test]
    public function aCreditWhollyMadeOfTaxReliefStillCarriesItsCodes(): void
    {
        // The edge of the keep-the-codes branch, from the credit's side: tax exactly
        // equal to the credit is a wholly inclusive-taxed credit. Its net of tax is
        // zero, not negative, so the credit carries the relief and the placement none.
        $pricing = OrderNettingPolicy::split(OrderOrigin::CreditNote, new OrderTotals(self::gbp('-20.00'), [
            new TaxTotal('VAT_STD', self::gbp('-20.00')),
        ]));

        self::assertSame([], $pricing->totals->taxes);
        self::assertSame([['VAT_STD', 'GBP 20.00']], self::taxes($pricing->creditExcess));
        self::assertTrue($pricing->creditExcess->netOfTax()->isZero());
        self::assertTrue($pricing->netsToCredit());
    }

    #[Test]
    public function aCreditThatWouldRelieveMoreTaxThanItIsWorthLeavesTheReliefOnThePlacement(): void
    {
        // An exempt 110.00 charge against a standard-rated 120.00 credit carrying 20.00
        // of VAT: -10.00 gross, of which -20.00 is VAT. Relieve 20.00, earn 10.00, owe
        // the customer 10.00. A credit carrying the codes would have a net of -10.00, so
        // the placement keeps them and the credit is the untaxed gross.
        $pricing = OrderNettingPolicy::split(OrderOrigin::Adjustment, new OrderTotals(self::gbp('-10.00'), [
            new TaxTotal('VAT_STD', self::gbp('-20.00')),
        ]));

        self::assertSame('GBP 0.00', (string) $pricing->totals->amountDue);
        self::assertSame([['VAT_STD', 'GBP -20.00']], self::taxes($pricing->totals));
        self::assertSame('GBP 20.00', (string) $pricing->totals->netOfTax());
        self::assertSame('GBP 10.00', (string) $pricing->creditExcess->amountDue);
        self::assertSame([], $pricing->creditExcess->taxes);
        self::assertTrue($pricing->netsToCredit());
    }

    #[Test]
    public function aPennyPastTheEdgeMovesTheWholeReliefOntoThePlacement(): void
    {
        $pricing = OrderNettingPolicy::split(OrderOrigin::CreditNote, new OrderTotals(self::gbp('-19.99'), [
            new TaxTotal('VAT_STD', self::gbp('-20.00')),
        ]));

        self::assertSame([['VAT_STD', 'GBP -20.00']], self::taxes($pricing->totals));
        self::assertSame('GBP 19.99', (string) $pricing->creditExcess->amountDue);
        self::assertSame([], $pricing->creditExcess->taxes);
    }

    #[Test]
    public function aPlacementKeepingTheCodesKeepsEveryCodeAsPricedAndInOrder(): void
    {
        // Mixed codes, one owed and one relieved: the placement carries both exactly,
        // so placement plus credit is still the document per code.
        $pricing = OrderNettingPolicy::split(OrderOrigin::RecurringInvoice, new OrderTotals(self::gbp('-10.00'), [
            new TaxTotal('VAT_RED', self::gbp('5.00')),
            new TaxTotal('VAT_STD', self::gbp('-30.00')),
        ]));

        self::assertSame(
            [
                ['VAT_RED', 'GBP 5.00'],
                ['VAT_STD', 'GBP -30.00'],
            ],
            self::taxes($pricing->totals),
        );
        self::assertSame('GBP 25.00', (string) $pricing->totals->netOfTax());
        self::assertSame('GBP 10.00', (string) $pricing->creditExcess->amountDue);
        self::assertSame([], $pricing->creditExcess->taxes);
    }

    #[Test]
    #[DataProvider('freshSaleOrigins')]
    public function aFreshSaleThatNetsBelowZeroIsStillRefused(OrderOrigin $origin): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An order cannot be placed with a negative amount due.');

        OrderNettingPolicy::split($origin, new OrderTotals(self::gbp('-0.01'), []));
    }

    /** @return iterable<string, array{OrderOrigin}> */
    public static function freshSaleOrigins(): iterable
    {
        yield 'checkout' => [OrderOrigin::Checkout];
        yield 'quote accepted' => [OrderOrigin::QuoteAccepted];
        yield 'manual' => [OrderOrigin::Manual];
    }

    #[Test]
    public function theCreditExcessKeepsTheScaleOfTheNetAmount(): void
    {
        $pricing = OrderNettingPolicy::split(OrderOrigin::CreditNote, new OrderTotals(self::gbp('-0.01'), []));

        self::assertSame('GBP 0.00', (string) $pricing->totals->amountDue);
        self::assertSame('GBP 0.01', (string) $pricing->creditExcess->amountDue);
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /**
     * @return list<array{string, string}>
     */
    private static function taxes(OrderTotals $totals): array
    {
        $taxes = [];

        foreach ($totals->taxes as $tax) {
            $taxes[] = [$tax->code, (string) $tax->amount];
        }

        return $taxes;
    }
}
