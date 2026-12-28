<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(OrderLine::class)]
final class OrderLineTest extends TestCase
{
    #[Test]
    public function itSnapshotsAPricedLine(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'price', 'price_1');
        $line = new OrderLine(
            LineId::fromString('line-1'),
            Some($ref),
            'Annual plan',
            2,
            Money::of('20.00', 'GBP'),
            [new DiscountSnapshot(None(), 'Loyalty', DiscountKind::Fixed, Money::of('2.00', 'GBP'))],
            [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'))],
            Money::of('42.00', 'GBP'),
        );

        self::assertTrue($line->lineId->equals(LineId::fromString('line-1')));
        self::assertTrue($line->externalProductRef->isSome());
        self::assertSame('Annual plan', $line->description);
        self::assertSame(2, $line->quantity);
        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo($line->lineTotal));
        self::assertSame('GBP', $line->currency()->getCurrencyCode());
    }

    #[Test]
    public function itRejectsAnEmptyDescription(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line description cannot be empty.');

        $this->line(description: '');
    }

    #[Test]
    public function itRejectsAQuantityBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line quantity must be at least one.');

        $this->line(quantity: 0);
    }

    #[Test]
    public function itAcceptsAQuantityOfExactlyOne(): void
    {
        self::assertSame(1, $this->line(quantity: 1)->quantity);
    }

    #[Test]
    public function itRejectsALineTotalInADifferentCurrencyToTheUnitAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line total must share the unit amount currency.');

        $this->line(unitAmount: Money::of('20.00', 'GBP'), lineTotal: Money::of('20.00', 'USD'));
    }

    #[Test]
    public function itRejectsADiscountInADifferentCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line discount must share the line currency.');

        $this->line(
            lineDiscounts: [new DiscountSnapshot(None(), 'X', DiscountKind::Fixed, Money::of('1.00', 'USD'))],
            lineTotal: Money::of('42.00', 'GBP'),
        );
    }

    #[Test]
    public function itRejectsATaxLineInADifferentCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line tax must share the line currency.');

        $this->line(
            taxLines: [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('1.00', 'USD'))],
            lineTotal: Money::of('42.00', 'GBP'),
        );
    }

    #[Test]
    public function aPositiveLineIsNotSigned(): void
    {
        self::assertFalse($this->line(unitAmount: Money::of('20.00', 'GBP'))->isSigned());
    }

    #[Test]
    public function aNegativeUnitAmountMakesTheLineSigned(): void
    {
        self::assertTrue($this->line(unitAmount: Money::of('-5.00', 'GBP'))->isSigned());
    }

    #[Test]
    public function aNegativeLineTotalMakesTheLineSigned(): void
    {
        self::assertTrue(
            $this->line(
                quantity: 1,
                unitAmount: Money::of('5.00', 'GBP'),
                lineDiscounts: [new DiscountSnapshot(None(), 'Refund', DiscountKind::Fixed, Money::of('20.00', 'GBP'))],
                taxLines: [],
            )->isSigned(),
        );
    }

    #[Test]
    public function aFullyNegativeLineIsSigned(): void
    {
        self::assertTrue($this->line(unitAmount: Money::of('-5.00', 'GBP'))->isSigned());
    }

    #[Test]
    public function itIsEqualWhenEveryComponentMatches(): void
    {
        self::assertTrue($this->line()->equals($this->line()));
    }

    #[Test]
    public function itDiffersOnAnyComponent(): void
    {
        $base = $this->line();

        self::assertFalse($base->equals($this->line(lineId: LineId::fromString('other'))), 'line id');
        self::assertFalse($base->equals($this->line(description: 'Other')), 'description');
        self::assertFalse($base->equals($this->line(quantity: 3)), 'quantity');
        self::assertFalse($base->equals($this->line(unitAmount: Money::of('99.00', 'GBP'))), 'unit amount alone');
        self::assertFalse($base->equals($this->line(externalProductRef: None())), 'product ref presence');
        self::assertFalse(
            $base->equals($this->line(externalProductRef: Some(
                new ExternalRef(Provider::fromString('stripe'), 'price', 'price_2'),
            ))),
            'a present product reference that differs by value',
        );
        self::assertFalse($base->equals($this->line(lineDiscounts: [])), 'discount count');
        self::assertFalse($base->equals($this->line(taxLines: [])), 'tax count');
    }

    #[Test]
    public function twoLinesWithoutAProductReferenceAreEqual(): void
    {
        self::assertTrue(
            $this->line(externalProductRef: None())->equals($this->line(externalProductRef: None())),
            'Two lines that both lack a product reference must still compare equal.',
        );
    }

    #[Test]
    public function itDiffersWhenAContainedDiscountDiffers(): void
    {
        $base = $this->line(lineDiscounts: [new DiscountSnapshot(
            None(),
            'A',
            DiscountKind::Fixed,
            Money::of('1.00', 'GBP'),
        )]);
        $other = $this->line(lineDiscounts: [new DiscountSnapshot(
            None(),
            'B',
            DiscountKind::Fixed,
            Money::of('1.00', 'GBP'),
        )]);

        self::assertFalse($base->equals($other));
    }

    #[Test]
    public function itDiffersWhenAContainedTaxLineDiffers(): void
    {
        $base = $this->line(taxLines: [new TaxLine(
            'VAT_STD',
            'VAT',
            TaxTreatment::Exclusive,
            Money::of('1.00', 'GBP'),
        )]);
        $other = $this->line(taxLines: [new TaxLine(
            'LEVY',
            'LEVY',
            TaxTreatment::Exclusive,
            Money::of('1.00', 'GBP'),
        )]);

        self::assertFalse($base->equals($other));
    }

    #[Test]
    public function itRejectsALineTotalThatDoesNotReconcile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'An order line total must equal its quantity times unit amount, less its discounts, plus its exclusive tax.',
        );

        // 2 x 20.00 less 2.00 discount plus 4.00 exclusive VAT is 42.00, not 50.00.
        $this->line(lineTotal: Money::of('50.00', 'GBP'));
    }

    #[Test]
    public function itAddsExclusiveTaxOnTopOfTheSubtotal(): void
    {
        $line = $this->line();

        self::assertTrue(Money::of('38.00', 'GBP')->isEqualTo($line->subtotal()));
        self::assertTrue(Money::of('4.00', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertTrue(Money::of('38.00', 'GBP')->isEqualTo($line->netOfTax()));
        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo($line->lineTotal));
    }

    #[Test]
    public function itHoldsInclusiveTaxWithinTheLineTotal(): void
    {
        $line = $this->line(
            quantity: 1,
            unitAmount: Money::of('120.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('20.00', 'GBP'))],
            lineTotal: Money::of('120.00', 'GBP'),
        );

        self::assertTrue(Money::of('120.00', 'GBP')->isEqualTo($line->subtotal()));
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($line->netOfTax()));
    }

    #[Test]
    public function itRejectsAnInclusiveTaxThatExceedsTheLineTotal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line\'s tax cannot exceed its total.');

        $this->line(
            quantity: 1,
            unitAmount: Money::of('10.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('12.00', 'GBP'))],
            lineTotal: Money::of('10.00', 'GBP'),
        );
    }

    #[Test]
    public function itRejectsACreditLineWhoseTaxOvershootsItsTotal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An order line\'s tax cannot exceed its total.');

        // Total -12.00 but -17.00 of tax leaves a positive net: the tax has
        // overshot past the credit it is a tax on.
        $this->line(
            quantity: 1,
            unitAmount: Money::of('-10.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [
                new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('-2.00', 'GBP')),
                new TaxLine('LEVY', 'LEVY', TaxTreatment::Inclusive, Money::of('-15.00', 'GBP')),
            ],
            lineTotal: Money::of('-12.00', 'GBP'),
        );
    }

    #[Test]
    public function itReconcilesExclusiveTaxListedAfterAnInclusiveOne(): void
    {
        // 100.00 carrying 20.00 of inclusive VAT, plus 5.00 of an exclusive levy on top. Only the
        // exclusive component adds to the total, wherever it sits in the list: an inclusive
        // line ahead of it must be skipped, not end the reconciliation.
        $line = $this->line(
            quantity: 1,
            unitAmount: Money::of('100.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [
                new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('20.00', 'GBP')),
                new TaxLine('LEVY', 'LEVY', TaxTreatment::Exclusive, Money::of('5.00', 'GBP')),
            ],
            lineTotal: Money::of('105.00', 'GBP'),
        );

        self::assertTrue(Money::of('25.00', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertTrue(Money::of('80.00', 'GBP')->isEqualTo($line->netOfTax()));
    }

    #[Test]
    public function itReconcilesASignedCreditLine(): void
    {
        $line = $this->line(
            quantity: 1,
            unitAmount: Money::of('-12.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('-2.40', 'GBP'))],
            lineTotal: Money::of('-14.40', 'GBP'),
        );

        self::assertTrue($line->isSigned());
        self::assertTrue(Money::of('-2.40', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertTrue(Money::of('-12.00', 'GBP')->isEqualTo($line->netOfTax()));
    }

    #[Test]
    public function itReconcilesALineWithNoTaxAtAll(): void
    {
        $line = $this->line(
            quantity: 3,
            unitAmount: Money::of('5.00', 'GBP'),
            lineDiscounts: [],
            taxLines: [],
            lineTotal: Money::of('15.00', 'GBP'),
        );

        self::assertTrue(Money::of('0.00', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertTrue(Money::of('15.00', 'GBP')->isEqualTo($line->netOfTax()));
    }

    /**
     * @param Option<ExternalRef>|null    $externalProductRef
     * @param list<DiscountSnapshot>|null $lineDiscounts
     * @param list<TaxLine>|null          $taxLines
     */
    private function line(
        ?LineId $lineId = null,
        ?Option $externalProductRef = null,
        string $description = 'Widget',
        int $quantity = 2,
        ?Money $unitAmount = null,
        ?array $lineDiscounts = null,
        ?array $taxLines = null,
        ?Money $lineTotal = null,
    ): OrderLine {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'price', 'price_1');

        $unit = $unitAmount ?? Money::of('20.00', 'GBP');
        $discounts = $lineDiscounts ?? [
            new DiscountSnapshot(None(), 'Loyalty', DiscountKind::Fixed, Money::of('2.00', 'GBP')),
        ];
        $taxes = $taxLines ?? [new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'))];

        return new OrderLine(
            $lineId ?? LineId::fromString('line-1'),
            $externalProductRef ?? Some($ref),
            $description,
            $quantity,
            $unit,
            $discounts,
            $taxes,
            $lineTotal ?? self::reconcile($unit, $quantity, $discounts, $taxes),
        );
    }

    /**
     * The total the components add up to. Tests that vary one component get a
     * consistent line for free; only a test deliberately probing the
     * reconciliation guard passes an explicit total.
     *
     * @param list<DiscountSnapshot> $discounts
     * @param list<TaxLine>          $taxes
     */
    private static function reconcile(Money $unit, int $quantity, array $discounts, array $taxes): Money
    {
        $total = $unit->multipliedBy($quantity);

        foreach ($discounts as $discount) {
            $total = $total->minus($discount->appliedAmount);
        }

        foreach ($taxes as $tax) {
            if (!$tax->addsToLineTotal()) {
                continue;
            }

            $total = $total->plus($tax->amount);
        }

        return $total;
    }
}
