<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementLine::class)]
final class LenderStatementLineTest extends TestCase
{
    private function line(string $id = 'ADV-1', string $amount = '900.00'): LenderStatementLine
    {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id),
            Money::of($amount, 'GBP'),
        );
    }

    #[Test]
    public function aLineCarriesItsReferenceAndSignedAmount(): void
    {
        $line = $this->line('ADV-1', '-400.00');

        self::assertTrue($line->reference->equals(
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'ADV-1'),
        ));
        self::assertTrue($line->amount->isEqualTo(Money::of('-400.00', 'GBP')));
    }

    #[Test]
    public function aZeroLineIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lender statement line cannot be zero.');

        $this->line('ADV-1', '0.00');
    }

    #[Test]
    public function equalLinesAreEqual(): void
    {
        self::assertTrue($this->line()->equals($this->line()));
    }

    #[Test]
    public function linesDifferingInReferenceOrAmountAreNotEqual(): void
    {
        self::assertFalse($this->line('ADV-1')->equals($this->line('ADV-2')));
        self::assertFalse($this->line('ADV-1', '900.00')->equals($this->line('ADV-1', '800.00')));
    }
}
