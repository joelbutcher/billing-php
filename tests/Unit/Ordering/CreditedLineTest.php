<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditedLine::class)]
final class CreditedLineTest extends TestCase
{
    #[Test]
    public function itNamesTheLineItCreditsAndWhenThatLineWasSupplied(): void
    {
        $ref = $this->ref();

        self::assertTrue($ref->order->equals(OrderId::fromString('order-1')));
        self::assertTrue($ref->line->equals(LineId::fromString('line-1')));
        self::assertTrue($ref->taxPoint->isEqualTo(Instant::of(1_700_000_000)));
    }

    #[Test]
    public function itIsEqualOnlyWhenOrderLineAndTaxPointAllMatch(): void
    {
        $ref = $this->ref();

        self::assertTrue($ref->equals($this->ref()));
        self::assertFalse($ref->equals($this->ref(order: 'order-2')));
        self::assertFalse($ref->equals($this->ref(line: 'line-2')));
        self::assertFalse($ref->equals($this->ref(taxPoint: 1_700_000_001)));
    }

    private function ref(
        string $order = 'order-1',
        string $line = 'line-1',
        int $taxPoint = 1_700_000_000,
    ): CreditedLine {
        return new CreditedLine(OrderId::fromString($order), LineId::fromString($line), Instant::of($taxPoint));
    }
}
