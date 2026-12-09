<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaxLine::class)]
final class TaxLineTest extends TestCase
{
    #[Test]
    public function itExposesItsCodeLabelTreatmentAndAmount(): void
    {
        $tax = new TaxLine('VAT_STD', 'VAT 20%', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));

        self::assertSame('VAT_STD', $tax->code);
        self::assertSame('VAT 20%', $tax->label);
        self::assertSame(TaxTreatment::Exclusive, $tax->treatment);
        self::assertTrue(Money::of('4.00', 'GBP')->isEqualTo($tax->amount));
    }

    #[Test]
    public function itRejectsAnEmptyLabel(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TaxLine('VAT_STD', '', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));
    }

    #[Test]
    public function itRejectsAnEmptyCode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TaxLine('', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));
    }

    #[Test]
    public function itIsEqualOnlyWhenEveryComponentMatches(): void
    {
        $tax = new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));

        self::assertTrue($tax->equals(
            new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP')),
        ));
        self::assertFalse($tax->equals(new TaxLine('LEVY', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'))));
        self::assertFalse($tax->equals(
            new TaxLine('VAT_STD', 'LEVY', TaxTreatment::Exclusive, Money::of('4.00', 'GBP')),
        ));
        self::assertFalse($tax->equals(
            new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('4.00', 'GBP')),
        ));
        self::assertFalse($tax->equals(
            new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('5.00', 'GBP')),
        ));
        self::assertFalse($tax->equals(
            new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'USD')),
        ));
    }

    #[Test]
    public function onlyExclusiveTaxAddsToTheLineTotal(): void
    {
        $exclusive = new TaxLine('VAT_STD', 'VAT', TaxTreatment::Exclusive, Money::of('4.00', 'GBP'));
        $inclusive = new TaxLine('VAT_STD', 'VAT', TaxTreatment::Inclusive, Money::of('4.00', 'GBP'));

        self::assertTrue($exclusive->addsToLineTotal());
        self::assertFalse($inclusive->addsToLineTotal());
    }
}
