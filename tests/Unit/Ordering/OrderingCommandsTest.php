<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\AdjustOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ApplyDiscount;
use JoelButcher\Billing\Core\Ordering\Command\CancelOrder;
use JoelButcher\Billing\Core\Ordering\Command\CompleteOrder;
use JoelButcher\Billing\Core\Ordering\Command\CreditOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\MarkPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkUnpaid;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Ordering\Command\RecordLineCredit;
use JoelButcher\Billing\Core\Ordering\Command\RemoveOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversClass(DraftOrder::class)]
#[CoversClass(AddOrderLine::class)]
#[CoversClass(RemoveOrderLine::class)]
#[CoversClass(AdjustOrderLine::class)]
#[CoversClass(CreditOrderLine::class)]
#[CoversClass(RecordLineCredit::class)]
#[CoversClass(ApplyDiscount::class)]
#[CoversClass(PlaceOrder::class)]
#[CoversClass(SetPaymentDeadline::class)]
#[CoversClass(ExpireOrder::class)]
#[CoversClass(SuspendSettlement::class)]
#[CoversClass(ResumeSettlement::class)]
#[CoversClass(CancelOrder::class)]
#[CoversClass(MarkPartiallyPaid::class)]
#[CoversClass(MarkPaid::class)]
#[CoversClass(MarkPartiallyRefunded::class)]
#[CoversClass(MarkRefunded::class)]
#[CoversClass(MarkUnpaid::class)]
#[CoversClass(CompleteOrder::class)]
final class OrderingCommandsTest extends TestCase
{
    #[Test]
    public function draftOrderCarriesItsFields(): void
    {
        $command = new DraftOrder(
            OrderId::fromString('order-1'),
            CustomerId::fromString('cust-1'),
            OrderOrigin::Checkout,
            Currency::of('GBP'),
        );

        self::assertTrue($command->orderId->equals(OrderId::fromString('order-1')));
        self::assertTrue($command->customerId->equals(CustomerId::fromString('cust-1')));
        self::assertSame(OrderOrigin::Checkout, $command->origin);
        self::assertSame('GBP', $command->currency->getCurrencyCode());
    }

    #[Test]
    public function lineCommandsCarryTheirLine(): void
    {
        $line = $this->line();

        self::assertTrue(new AddOrderLine($line)->line->equals($line));
        self::assertTrue(new AdjustOrderLine($line)->line->equals($line));
        self::assertTrue(new RemoveOrderLine(LineId::fromString('line-1'))->lineId->equals(LineId::fromString(
            'line-1',
        )));
    }

    #[Test]
    public function creditOrderLineCarriesItsCreditAndTax(): void
    {
        $position = new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(1)),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            [new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::zero('GBP'))],
        );
        $tax = new TaxTotal('VAT_STD', Money::of('8.00', 'GBP'));

        $command = new CreditOrderLine(
            LineId::fromString('credit-1'),
            $position,
            Money::of('40.00', 'GBP'),
            [$tax],
            'Partial return',
        );

        self::assertTrue($command->lineId->equals(LineId::fromString('credit-1')));
        self::assertSame($position, $command->position);
        self::assertTrue(Money::of('40.00', 'GBP')->isEqualTo($command->net));
        self::assertSame([$tax], $command->taxes);
        self::assertSame('Partial return', $command->description);
    }

    #[Test]
    public function recordLineCreditCarriesTheReliefAndItsDocument(): void
    {
        $tax = new TaxTotal('VAT_STD', Money::of('8.00', 'GBP'));
        $document = RelievingDocument::creditNote(OrderId::fromString('note-1'), LineId::fromString('credit-1'));

        $command = new RecordLineCredit(LineId::fromString('line-1'), Money::of('40.00', 'GBP'), [$tax], $document);

        self::assertTrue($command->lineId->equals(LineId::fromString('line-1')));
        self::assertTrue(Money::of('40.00', 'GBP')->isEqualTo($command->net));
        self::assertSame([$tax], $command->taxes);
        self::assertSame($document, $command->relievedBy);
    }

    #[Test]
    public function applyDiscountCarriesItsDiscount(): void
    {
        $discount = new DiscountSnapshot(None(), 'X', DiscountKind::Fixed, Money::of('5.00', 'GBP'));

        self::assertTrue(new ApplyDiscount($discount)->discount->equals($discount));
    }

    #[Test]
    public function timeBearingCommandsCarryTheirInstants(): void
    {
        self::assertTrue(Instant::of(10)->isEqualTo(new PlaceOrder(Instant::of(10))->placedAt));
        self::assertTrue(Instant::of(20)->isEqualTo(new ExpireOrder(Instant::of(20))->expiredAt));

        $deadline = new SetPaymentDeadline(DeadlineId::fromString('dl-1'), Instant::of(30));
        self::assertTrue($deadline->deadlineId->equals(DeadlineId::fromString('dl-1')));
        self::assertTrue(Instant::of(30)->isEqualTo($deadline->deadlineAt));
    }

    #[Test]
    public function moneyBearingCommandsCarryTheirAmounts(): void
    {
        self::assertTrue(Money::of('1.00', 'GBP')->isEqualTo(new MarkPartiallyPaid(Money::of(
            '1.00',
            'GBP',
        ))->amountAllocated));
        self::assertTrue(Money::of('2.00', 'GBP')->isEqualTo(new MarkPaid(Money::of('2.00', 'GBP'))->amountAllocated));
        self::assertTrue(Money::of('3.00', 'GBP')->isEqualTo(new MarkPartiallyRefunded(Money::of(
            '3.00',
            'GBP',
        ))->amountRefunded));
        self::assertTrue(Money::of('4.00', 'GBP')->isEqualTo(new MarkRefunded(Money::of(
            '4.00',
            'GBP',
        ))->amountRefunded));
    }

    #[Test]
    public function markerCommandsInstantiate(): void
    {
        self::assertInstanceOf(SuspendSettlement::class, new SuspendSettlement());
        self::assertInstanceOf(ResumeSettlement::class, new ResumeSettlement());
        self::assertInstanceOf(CancelOrder::class, new CancelOrder());
        self::assertInstanceOf(MarkUnpaid::class, new MarkUnpaid());
        self::assertInstanceOf(CompleteOrder::class, new CompleteOrder());
    }

    private function line(): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Widget',
            1,
            Money::of('20.00', 'GBP'),
            [],
            [],
            Money::of('20.00', 'GBP'),
        );
    }
}
