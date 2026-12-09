<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use JoelButcher\Billing\Contracts\Settlement\SettlementLineStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementLineStatus::class)]
final class SettlementLineStatusTest extends TestCase
{
    #[Test]
    public function statusesAreStableWireValues(): void
    {
        self::assertSame('matched', SettlementLineStatus::Matched->value);
        self::assertSame('unmatched', SettlementLineStatus::Unmatched->value);
    }
}
