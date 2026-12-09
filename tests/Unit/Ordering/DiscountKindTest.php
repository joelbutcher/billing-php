<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DiscountKind::class)]
final class DiscountKindTest extends TestCase
{
    #[Test]
    public function itHasAStableSerializedValueForEveryCase(): void
    {
        self::assertSame('percentage', DiscountKind::Percentage->value);
        self::assertSame('fixed', DiscountKind::Fixed->value);
        self::assertCount(2, DiscountKind::cases());
    }
}
