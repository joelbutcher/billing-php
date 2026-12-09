<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderOrigin::class)]
final class OrderOriginTest extends TestCase
{
    #[Test]
    public function itHasAStableSerializedValueForEveryCase(): void
    {
        self::assertSame('checkout', OrderOrigin::Checkout->value);
        self::assertSame('quote_accepted', OrderOrigin::QuoteAccepted->value);
        self::assertSame('recurring_invoice', OrderOrigin::RecurringInvoice->value);
        self::assertSame('manual', OrderOrigin::Manual->value);
        self::assertSame('adjustment', OrderOrigin::Adjustment->value);
        self::assertSame('credit_note', OrderOrigin::CreditNote->value);
        self::assertCount(6, OrderOrigin::cases());
    }

    #[Test]
    public function everyDocumentThatRestatesAPriorCommitmentIsCorrective(): void
    {
        self::assertTrue(OrderOrigin::RecurringInvoice->isCorrective());
        self::assertTrue(OrderOrigin::Adjustment->isCorrective());
        self::assertTrue(OrderOrigin::CreditNote->isCorrective());
    }

    #[Test]
    public function everyDocumentThatOriginatesAFreshSaleIsNotCorrective(): void
    {
        self::assertFalse(OrderOrigin::Checkout->isCorrective());
        self::assertFalse(OrderOrigin::QuoteAccepted->isCorrective());
        self::assertFalse(OrderOrigin::Manual->isCorrective());
    }
}
