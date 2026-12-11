<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdvanceReturnKind::class)]
final class AdvanceReturnKindTest extends TestCase
{
    #[Test]
    public function itsValuesAreStoredInSagaStateAndNeverChange(): void
    {
        self::assertSame('clawback', AdvanceReturnKind::Clawback->value);
        self::assertSame('refund_to_lender', AdvanceReturnKind::RefundToLender->value);
        self::assertSame('early_ending', AdvanceReturnKind::EarlyEnding->value);
        self::assertCount(3, AdvanceReturnKind::cases());
    }
}
