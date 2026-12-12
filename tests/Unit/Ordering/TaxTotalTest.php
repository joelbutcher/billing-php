<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaxTotal::class)]
final class TaxTotalTest extends TestCase
{
    #[Test]
    public function itCarriesTheTaxCodeAndTheAmountTotalledUnderIt(): void
    {
        $total = new TaxTotal('VAT_STD', Money::of('20.00', 'GBP'));

        self::assertSame('VAT_STD', $total->code);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($total->amount));
    }

    #[Test]
    public function itRejectsAnEmptyCodeRatherThanProduceAMalformedLiabilityAccount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A tax total code cannot be empty.');

        new TaxTotal('', Money::of('20.00', 'GBP'));
    }
}
