<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancyKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementDiscrepancyKind::class)]
final class LenderStatementDiscrepancyKindTest extends TestCase
{
    #[Test]
    public function kindsAreStableWireValues(): void
    {
        self::assertSame('unmatched_line', LenderStatementDiscrepancyKind::UnmatchedLine->value);
        self::assertSame('amount_mismatch', LenderStatementDiscrepancyKind::AmountMismatch->value);
        self::assertSame('net_mismatch', LenderStatementDiscrepancyKind::NetMismatch->value);
    }
}
