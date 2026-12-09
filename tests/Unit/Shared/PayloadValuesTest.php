<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type\Exception\CoercionException;

#[CoversClass(PayloadValues::class)]
final class PayloadValuesTest extends TestCase
{
    #[Test]
    public function moneyEncodesToTheStableWireShape(): void
    {
        self::assertSame(
            ['amount' => '42.00', 'currency' => 'GBP'],
            PayloadValues::money(Money::of('42.00', 'GBP')),
            'Money must encode as an exact decimal string plus ISO currency code.',
        );
    }

    #[Test]
    public function moneyRoundTripsExactly(): void
    {
        $original = Money::of('1234.56', 'EUR');

        self::assertTrue(
            $original->isEqualTo(PayloadValues::moneyFrom(PayloadValues::money($original))),
            'Money must survive a payload round-trip without loss.',
        );
    }

    #[Test]
    public function moneyFromRejectsAMalformedPayload(): void
    {
        $this->expectException(CoercionException::class);

        PayloadValues::moneyFrom(['amount' => '42.00']);
    }

    #[Test]
    public function instantEncodesToTheStableWireShape(): void
    {
        self::assertSame(
            ['second' => 1_750_000_000, 'nano' => 500],
            PayloadValues::instant(Instant::of(1_750_000_000, 500)),
            'Instant must encode as epoch second plus nano adjustment.',
        );
    }

    #[Test]
    public function instantRoundTripsExactly(): void
    {
        $original = Instant::of(1_750_000_000, 123_456_789);

        self::assertTrue(
            $original->isEqualTo(PayloadValues::instantFrom(PayloadValues::instant($original))),
            'Instant must survive a payload round-trip without loss.',
        );
    }

    #[Test]
    public function instantFromRejectsAMalformedPayload(): void
    {
        $this->expectException(CoercionException::class);

        PayloadValues::instantFrom(['second' => 'not-an-int', 'nano' => []]);
    }
}
