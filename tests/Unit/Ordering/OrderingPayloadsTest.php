<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocumentType;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(OrderingPayloads::class)]
final class OrderingPayloadsTest extends TestCase
{
    #[Test]
    public function customerIdEncodesToItsStringAndBack(): void
    {
        self::assertSame('cust-1', OrderingPayloads::customerId(CustomerId::fromString('cust-1')));
        self::assertTrue(OrderingPayloads::customerIdFrom('cust-1')->equals(CustomerId::fromString('cust-1')));
    }

    #[Test]
    public function originEncodesToItsValueAndBack(): void
    {
        self::assertSame('recurring_invoice', OrderingPayloads::origin(OrderOrigin::RecurringInvoice));
        self::assertSame(OrderOrigin::Manual, OrderingPayloads::originFrom('manual'));
        self::assertSame('adjustment', OrderingPayloads::origin(OrderOrigin::Adjustment));
        self::assertSame(OrderOrigin::CreditNote, OrderingPayloads::originFrom('credit_note'));
    }

    #[Test]
    public function currencyEncodesToItsCodeAndBack(): void
    {
        self::assertSame('GBP', OrderingPayloads::currency(Currency::of('GBP')));
        self::assertSame('GBP', OrderingPayloads::currencyFrom('GBP')->getCurrencyCode());
    }

    #[Test]
    public function externalRefEncodesToItsWireShapeAndBack(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');

        self::assertSame(
            ['provider' => 'stripe', 'type' => 'coupon', 'id' => 'SAVE10'],
            OrderingPayloads::externalRef($ref),
        );
        self::assertTrue(OrderingPayloads::externalRefFrom(OrderingPayloads::externalRef($ref))->equals($ref));
    }

    #[Test]
    public function optionalExternalRefEncodesNoneAsNull(): void
    {
        self::assertNull(OrderingPayloads::optionalExternalRef(None()));
        self::assertTrue(OrderingPayloads::optionalExternalRefFrom(null)->isNone());
    }

    #[Test]
    public function optionalExternalRefRoundTripsSome(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');
        $encoded = OrderingPayloads::optionalExternalRef(Some($ref));

        self::assertSame(['provider' => 'stripe', 'type' => 'coupon', 'id' => 'SAVE10'], $encoded);

        $decoded = OrderingPayloads::optionalExternalRefFrom($encoded);
        self::assertTrue($decoded->isSome());
        self::assertTrue($decoded->expect('the ref was encoded as Some')->equals($ref));
    }

    #[Test]
    public function discountEncodesToItsWireShapeWithACoupon(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');
        $discount = new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP'));

        self::assertSame(
            [
                'discount_ref' => ['provider' => 'stripe', 'type' => 'coupon', 'id' => 'SAVE10'],
                'label' => 'Launch',
                'kind' => 'percentage',
                'applied_amount' => ['amount' => '10.00', 'currency' => 'GBP'],
            ],
            OrderingPayloads::discount($discount),
        );
        self::assertTrue(OrderingPayloads::discountFrom(OrderingPayloads::discount($discount))->equals($discount));
    }

    #[Test]
    public function discountRoundTripsWithoutACoupon(): void
    {
        $discount = new DiscountSnapshot(None(), 'Goodwill', DiscountKind::Fixed, Money::of('5.00', 'GBP'));
        $encoded = OrderingPayloads::discount($discount);

        self::assertNull($encoded['discount_ref']);
        self::assertTrue(OrderingPayloads::discountFrom($encoded)->equals($discount));
    }

    #[Test]
    public function creditedLineEncodesToItsWireShapeAndBack(): void
    {
        $credits = new CreditedLine(
            OrderId::fromString('order-1'),
            LineId::fromString('line-1'),
            Instant::of(1_700_000_000),
        );

        self::assertSame(
            [
                'order' => 'order-1',
                'line' => 'line-1',
                'tax_point' => ['second' => 1_700_000_000, 'nano' => 0],
            ],
            OrderingPayloads::creditedLine($credits),
        );
        self::assertTrue(OrderingPayloads::creditedLineFrom(OrderingPayloads::creditedLine($credits))->equals(
            $credits,
        ));
    }

    #[Test]
    public function aRelievingDocumentEncodesToItsTypeIdAndLineAndBack(): void
    {
        $document = new RelievingDocument(RelievingDocumentType::Refund, 'ref-1', LineId::fromString('line-1'));

        self::assertSame(
            ['type' => 'refund', 'id' => 'ref-1', 'line' => 'line-1'],
            OrderingPayloads::relievingDocument($document),
        );
        self::assertTrue(OrderingPayloads::relievingDocumentFrom([
            'type' => 'credit_note',
            'id' => 'note-1',
            'line' => 'credit-2',
        ])->equals(new RelievingDocument(RelievingDocumentType::CreditNote, 'note-1', LineId::fromString('credit-2'))));
    }

    #[Test]
    public function taxLineEncodesToItsWireShapeAndBack(): void
    {
        $tax = new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));

        self::assertSame(
            [
                'code' => 'VAT_STD',
                'label' => 'VAT',
                'treatment' => 'exclusive',
                'amount' => ['amount' => '4.00', 'currency' => 'GBP'],
            ],
            OrderingPayloads::taxLine($tax),
        );
        self::assertTrue(OrderingPayloads::taxLineFrom(OrderingPayloads::taxLine($tax))->equals($tax));
    }

    #[Test]
    public function lineEncodesToItsFullWireShape(): void
    {
        self::assertSame(
            [
                'line_id' => 'line-1',
                'product_ref' => ['provider' => 'stripe', 'type' => 'price', 'id' => 'price_1'],
                'description' => 'Annual plan',
                'quantity' => 2,
                'unit_amount' => ['amount' => '20.00', 'currency' => 'GBP'],
                'line_discounts' => [
                    [
                        'discount_ref' => null,
                        'label' => 'Loyalty',
                        'kind' => 'fixed',
                        'applied_amount' => ['amount' => '2.00', 'currency' => 'GBP'],
                    ],
                ],
                'tax_lines' => [
                    [
                        'code' => 'VAT_STD',
                        'label' => 'VAT',
                        'treatment' => 'exclusive',
                        'amount' => ['amount' => '4.00', 'currency' => 'GBP'],
                    ],
                ],
                'line_total' => ['amount' => '42.00', 'currency' => 'GBP'],
            ],
            OrderingPayloads::line($this->line()),
        );
    }

    #[Test]
    public function lineRoundTripsWithAllComponents(): void
    {
        $line = $this->line();

        self::assertTrue(OrderingPayloads::lineFrom(OrderingPayloads::line($line))->equals($line));
    }

    #[Test]
    public function lineRoundTripsWithNoProductRefAndEmptyCollections(): void
    {
        $line = new OrderLine(
            LineId::fromString('line-2'),
            None(),
            'Bare',
            1,
            Money::of('5.00', 'GBP'),
            [],
            [],
            Money::of('5.00', 'GBP'),
        );

        $decoded = OrderingPayloads::lineFrom(OrderingPayloads::line($line));

        self::assertTrue($decoded->equals($line));
        self::assertTrue($decoded->externalProductRef->isNone());
        self::assertSame([], $decoded->lineDiscounts);
        self::assertSame([], $decoded->taxLines);
    }

    #[Test]
    public function orderTotalsRoundTripThroughTheirSeparatelyEncodedHalves(): void
    {
        $totals = new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]);

        $encoded = OrderingPayloads::taxTotals($totals);

        self::assertSame(
            [
                ['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']],
                ['code' => 'VAT_RED', 'amount' => ['amount' => '6.00', 'currency' => 'GBP']],
            ],
            $encoded,
        );

        $decoded = OrderingPayloads::totalsFrom(['amount' => '126.00', 'currency' => 'GBP'], $encoded);

        self::assertTrue($decoded->amountDue->isEqualTo($totals->amountDue));
        self::assertSame('VAT_STD', $decoded->taxes[0]->code);
        self::assertTrue($decoded->taxes[0]->amount->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertSame('VAT_RED', $decoded->taxes[1]->code);
        self::assertTrue($decoded->taxes[1]->amount->isEqualTo(Money::of('6.00', 'GBP')));
    }

    #[Test]
    public function anUntaxedOrderEncodesAnEmptyTaxListAndDecodesBackToOne(): void
    {
        self::assertSame([], OrderingPayloads::taxTotals(new OrderTotals(Money::of('42.00', 'GBP'), [])));
        self::assertSame([], OrderingPayloads::totalsFrom(['amount' => '42.00', 'currency' => 'GBP'], [])->taxes);
    }

    /**
     * The breakdown alone, with no gross beside it, is the shape a ledger
     * transaction stores. A signed code survives as signed: on a netted credit a
     * negative code is tax still owed, and dropping the sign would relieve it.
     */
    #[Test]
    public function aBareTaxBreakdownRoundTripsInOrderWithItsSigns(): void
    {
        $encoded = OrderingPayloads::taxBreakdown([
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-6.00', 'GBP')),
        ]);

        self::assertSame(
            [
                ['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']],
                ['code' => 'VAT_RED', 'amount' => ['amount' => '-6.00', 'currency' => 'GBP']],
            ],
            $encoded,
        );

        $decoded = OrderingPayloads::taxBreakdownFrom($encoded);

        self::assertCount(2, $decoded);
        self::assertSame('VAT_STD', $decoded[0]->code);
        self::assertTrue($decoded[0]->amount->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertSame('VAT_RED', $decoded[1]->code);
        self::assertTrue($decoded[1]->amount->isEqualTo(Money::of('-6.00', 'GBP')));
        self::assertSame([], OrderingPayloads::taxBreakdownFrom([]));
    }

    private function line(): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-1'),
            Some(new ExternalRef(Provider::fromString('stripe'), 'price', 'price_1')),
            'Annual plan',
            2,
            Money::of('20.00', 'GBP'),
            [new DiscountSnapshot(None(), 'Loyalty', DiscountKind::Fixed, Money::of('2.00', 'GBP'))],
            [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'))],
            Money::of('42.00', 'GBP'),
        );
    }
}
