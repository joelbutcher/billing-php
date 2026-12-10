<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationOpened::class)]
#[CoversClass(AllocationRecorded::class)]
#[CoversClass(AllocationReversed::class)]
#[CoversClass(AllocationOverpaymentDetected::class)]
#[CoversClass(AllocationClosed::class)]
final class AllocationEventsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function lineCap(string $line, string $amount): AllocatedAmount
    {
        return new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString($line)),
            $this->gbp($amount),
        );
    }

    #[Test]
    public function anOpenedFactCarriesTheOrderTotalAndLineCaps(): void
    {
        $event = new AllocationOpened(OrderId::fromString('order-1'), $this->gbp('50.00'), [
            $this->lineCap('goods', '30.00'),
            $this->lineCap('service', '20.00'),
        ]);

        self::assertSame('order-1', $event->order->value);
        self::assertTrue($event->obligationTotal->isEqualTo($this->gbp('50.00')));
        self::assertCount(2, $event->lineCaps);
    }

    #[Test]
    public function anOpenedFactRoundTripsWithLineCaps(): void
    {
        $event = new AllocationOpened(OrderId::fromString('order-1'), $this->gbp('50.00'), [
            $this->lineCap('goods', '30.00'),
            $this->lineCap('service', '20.00'),
        ]);

        $restored = AllocationOpened::fromPayload($event->toPayload());

        self::assertSame('order-1', $restored->order->value);
        self::assertTrue($restored->obligationTotal->isEqualTo($this->gbp('50.00')));
        self::assertCount(2, $restored->lineCaps);
        self::assertTrue($restored->lineCaps[0]->equals($this->lineCap('goods', '30.00')));
        self::assertTrue($restored->lineCaps[1]->equals($this->lineCap('service', '20.00')));
    }

    #[Test]
    public function anOpenedFactRoundTripsWithNoLineCaps(): void
    {
        $event = new AllocationOpened(OrderId::fromString('order-1'), $this->gbp('42.00'), []);

        $restored = AllocationOpened::fromPayload($event->toPayload());

        self::assertSame('order-1', $restored->order->value);
        self::assertSame([], $restored->lineCaps);
    }

    #[Test]
    public function aRecordedFactCarriesTheSourceObligationAndAmount(): void
    {
        $event = new AllocationRecorded(
            FundingSourceRef::capturedPayment('pay-1'),
            $this->gbp('42.00'),
            ObligationRef::forOrder(OrderId::fromString('order-1')),
        );

        self::assertTrue($event->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($event->amount->isEqualTo($this->gbp('42.00')));
        self::assertTrue($event->obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))));
    }

    #[Test]
    public function aRecordedFactRoundTripsForALineObligation(): void
    {
        $event = new AllocationRecorded(
            FundingSourceRef::capturedPayment('pay-1'),
            $this->gbp('30.00'),
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
        );

        $restored = AllocationRecorded::fromPayload($event->toPayload());

        self::assertTrue($restored->source->equals($event->source));
        self::assertTrue($restored->amount->isEqualTo($this->gbp('30.00')));
        self::assertTrue($restored->obligation->equals($event->obligation));
    }

    #[Test]
    public function anOverpaymentFactCarriesTheSourceAndExactExcess(): void
    {
        $event = new AllocationOverpaymentDetected(FundingSourceRef::capturedPayment('pay-1'), $this->gbp('8.00'));

        self::assertTrue($event->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($event->excess->isEqualTo($this->gbp('8.00')));
    }

    #[Test]
    public function anOverpaymentFactRoundTrips(): void
    {
        $event = new AllocationOverpaymentDetected(FundingSourceRef::balanceApplication('bal-1'), $this->gbp('8.00'));

        $restored = AllocationOverpaymentDetected::fromPayload($event->toPayload());

        self::assertTrue($restored->source->equals($event->source));
        self::assertTrue($restored->excess->isEqualTo($this->gbp('8.00')));
    }

    #[Test]
    public function aReversedFactCarriesTheSourceObligationAndAmount(): void
    {
        $event = new AllocationReversed(
            FundingSourceRef::capturedPayment('pay-1'),
            $this->gbp('42.00'),
            ObligationRef::forOrder(OrderId::fromString('order-1')),
        );

        self::assertTrue($event->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($event->amount->isEqualTo($this->gbp('42.00')));
        self::assertTrue($event->obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))));
    }

    #[Test]
    public function aReversedFactRoundTripsForALineObligation(): void
    {
        $event = new AllocationReversed(
            FundingSourceRef::lenderAdvance('adv-1'),
            $this->gbp('20.00'),
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('service')),
        );

        $restored = AllocationReversed::fromPayload($event->toPayload());

        self::assertTrue($restored->source->equals($event->source));
        self::assertTrue($restored->amount->isEqualTo($this->gbp('20.00')));
        self::assertTrue($restored->obligation->equals($event->obligation));
    }

    #[Test]
    public function aClosedFactCarriesNothingAndRoundTrips(): void
    {
        $event = new AllocationClosed();

        self::assertSame([], $event->toPayload());
        self::assertInstanceOf(AllocationClosed::class, AllocationClosed::fromPayload([]));
    }
}
