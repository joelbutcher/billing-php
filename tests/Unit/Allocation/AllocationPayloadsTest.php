<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationPayloads::class)]
final class AllocationPayloadsTest extends TestCase
{
    #[Test]
    public function anAllocatedAmountRoundTripsForALineObligation(): void
    {
        $record = new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
            Money::of('30.00', 'GBP'),
        );

        $restored = AllocationPayloads::allocatedAmountFrom(AllocationPayloads::allocatedAmount($record));

        self::assertTrue($restored->equals($record));
    }

    #[Test]
    public function anAllocatedAmountEncodesItsObligationAndAmount(): void
    {
        $encoded = AllocationPayloads::allocatedAmount(
            new AllocatedAmount(ObligationRef::forOrder(OrderId::fromString('order-1')), Money::of('42.00', 'GBP')),
        );

        self::assertSame(
            [
                'obligation' => ['order' => 'order-1', 'line' => null],
                'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
            ],
            $encoded,
        );
    }

    #[Test]
    public function aFundingSourceEncodesToKindAndReference(): void
    {
        $encoded = AllocationPayloads::fundingSourceRef(FundingSourceRef::capturedPayment('pay-1'));

        self::assertSame(['kind' => 'captured_payment', 'reference' => 'pay-1'], $encoded);
    }

    #[Test]
    public function aFundingSourceRoundTrips(): void
    {
        $source = FundingSourceRef::lenderAdvance('adv-2');

        $restored = AllocationPayloads::fundingSourceRefFrom(AllocationPayloads::fundingSourceRef($source));

        self::assertTrue($restored->equals($source));
        self::assertSame(FundingSourceKind::LenderAdvance, $restored->kind);
    }

    #[Test]
    public function anOrderObligationEncodesWithANullLine(): void
    {
        $encoded = AllocationPayloads::obligationRef(ObligationRef::forOrder(OrderId::fromString('order-1')));

        self::assertSame(['order' => 'order-1', 'line' => null], $encoded);
    }

    #[Test]
    public function aLineObligationEncodesWithItsLine(): void
    {
        $encoded = AllocationPayloads::obligationRef(ObligationRef::forLine(
            OrderId::fromString('order-1'),
            LineId::fromString('goods'),
        ));

        self::assertSame(['order' => 'order-1', 'line' => 'goods'], $encoded);
    }

    #[Test]
    public function anOrderObligationRoundTrips(): void
    {
        $obligation = ObligationRef::forOrder(OrderId::fromString('order-1'));

        $restored = AllocationPayloads::obligationRefFrom(AllocationPayloads::obligationRef($obligation));

        self::assertTrue($restored->equals($obligation));
        self::assertFalse($restored->isLineLevel());
    }

    #[Test]
    public function aLineObligationRoundTrips(): void
    {
        $obligation = ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('service'));

        $restored = AllocationPayloads::obligationRefFrom(AllocationPayloads::obligationRef($obligation));

        self::assertTrue($restored->equals($obligation));
        self::assertTrue($restored->isLineLevel());
    }
}
