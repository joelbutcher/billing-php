<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderDiscountApplied;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdjusted;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineRemoved;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPaymentDeadlineSet;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type\Exception\CoercionException;

use function Superscript\Monads\Option\None;

#[CoversClass(OrderDrafted::class)]
#[CoversClass(OrderLineAdded::class)]
#[CoversClass(OrderCreditLineAdded::class)]
#[CoversClass(OrderLineCredited::class)]
#[CoversClass(OrderLineRemoved::class)]
#[CoversClass(OrderLineAdjusted::class)]
#[CoversClass(OrderDiscountApplied::class)]
#[CoversClass(OrderPlaced::class)]
#[CoversClass(OrderPaymentDeadlineSet::class)]
#[CoversClass(OrderExpired::class)]
#[CoversClass(OrderSettlementSuspended::class)]
#[CoversClass(OrderSettlementResumed::class)]
#[CoversClass(OrderCancelled::class)]
#[CoversClass(OrderMarkedPartiallyPaid::class)]
#[CoversClass(OrderMarkedPaid::class)]
#[CoversClass(OrderMarkedPartiallyRefunded::class)]
#[CoversClass(OrderMarkedRefunded::class)]
#[CoversClass(OrderMarkedUnpaid::class)]
#[CoversClass(OrderNettedToCredit::class)]
#[CoversClass(OrderCompleted::class)]
final class OrderEventsSerializationTest extends TestCase
{
    #[Test]
    public function orderDraftedCarriesCustomerOriginAndCurrency(): void
    {
        $event = new OrderDrafted(CustomerId::fromString('cust-1'), OrderOrigin::Checkout, Currency::of('GBP'));

        self::assertSame(['customer_id' => 'cust-1', 'origin' => 'checkout', 'currency' => 'GBP'], $event->toPayload());

        $restored = OrderDrafted::fromPayload($event->toPayload());
        self::assertTrue($restored->customerId->equals(CustomerId::fromString('cust-1')));
        self::assertSame(OrderOrigin::Checkout, $restored->origin);
        self::assertSame('GBP', $restored->currency->getCurrencyCode());
    }

    #[Test]
    public function orderLineAddedCarriesTheLineSnapshot(): void
    {
        $event = new OrderLineAdded($this->line());

        self::assertSame($this->line()->lineId->value, $event->toPayload()['line']['line_id']);
        self::assertTrue(OrderLineAdded::fromPayload($event->toPayload())->line->equals($this->line()));
    }

    #[Test]
    public function orderCreditLineAddedCarriesTheLineAndWhatItCredits(): void
    {
        $credits = new CreditedLine(
            OrderId::fromString('order-1'),
            LineId::fromString('line-1'),
            Instant::of(1_700_000_000),
        );
        $event = new OrderCreditLineAdded($this->line(), $credits);

        $payload = $event->toPayload();

        self::assertSame('order-1', $payload['credits']['order']);
        self::assertSame('line-1', $payload['credits']['line']);
        self::assertSame(1_700_000_000, $payload['credits']['tax_point']['second']);

        $decoded = OrderCreditLineAdded::fromPayload($payload);

        self::assertTrue($decoded->line->equals($this->line()));
        // The tax point survives the round trip: a later filing period cannot be
        // attributed without it.
        self::assertTrue($decoded->credits->equals($credits));
    }

    #[Test]
    public function orderLineCreditedCarriesTheReliefAndTheDocumentThatCarriesIt(): void
    {
        $event = new OrderLineCredited(
            LineId::fromString('line-1'),
            Money::of('40.00', 'GBP'),
            [new TaxTotal('VAT', Money::of('8.00', 'GBP'))],
            RelievingDocument::creditNote(OrderId::fromString('note-1'), LineId::fromString('credit-1')),
        );

        self::assertSame(
            [
                'line_id' => 'line-1',
                'net' => ['amount' => '40.00', 'currency' => 'GBP'],
                'taxes' => [['code' => 'VAT', 'amount' => ['amount' => '8.00', 'currency' => 'GBP']]],
                'relieved_by' => ['type' => 'credit_note', 'id' => 'note-1', 'line' => 'credit-1'],
            ],
            $event->toPayload(),
        );

        $decoded = OrderLineCredited::fromPayload($event->toPayload());

        self::assertTrue($decoded->lineId->equals(LineId::fromString('line-1')));
        self::assertTrue($decoded->net->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertCount(1, $decoded->taxes);
        self::assertSame('VAT', $decoded->taxes[0]->code);
        self::assertTrue($decoded->taxes[0]->amount->isEqualTo(Money::of('8.00', 'GBP')));
        self::assertTrue($decoded->relievedBy->equals(RelievingDocument::creditNote(
            OrderId::fromString('note-1'),
            LineId::fromString('credit-1'),
        )));
    }

    #[Test]
    public function orderLineCreditedNamesARefundThatRelievesTheLine(): void
    {
        $event = new OrderLineCredited(
            LineId::fromString('line-1'),
            Money::of('10.00', 'GBP'),
            [],
            RelievingDocument::refund(RefundId::fromString('ref-1'), LineId::fromString('line-1')),
        );

        self::assertSame(['type' => 'refund', 'id' => 'ref-1', 'line' => 'line-1'], $event->toPayload()['relieved_by']);
        self::assertTrue(OrderLineCredited::fromPayload(
            $event->toPayload(),
        )->relievedBy->equals(RelievingDocument::refund(RefundId::fromString('ref-1'), LineId::fromString('line-1'))));
    }

    #[Test]
    public function orderLineAdjustedCarriesTheLineSnapshot(): void
    {
        $event = new OrderLineAdjusted($this->line());

        self::assertTrue(OrderLineAdjusted::fromPayload($event->toPayload())->line->equals($this->line()));
    }

    #[Test]
    public function orderLineRemovedCarriesTheLineId(): void
    {
        $event = new OrderLineRemoved(LineId::fromString('line-9'));

        self::assertSame(['line_id' => 'line-9'], $event->toPayload());
        self::assertTrue(OrderLineRemoved::fromPayload($event->toPayload())->lineId->equals(LineId::fromString(
            'line-9',
        )));
    }

    #[Test]
    public function orderDiscountAppliedCarriesTheDiscount(): void
    {
        $discount = new DiscountSnapshot(None(), 'Goodwill', DiscountKind::Fixed, Money::of('5.00', 'GBP'));
        $event = new OrderDiscountApplied($discount);

        self::assertSame('Goodwill', $event->toPayload()['discount']['label']);
        self::assertTrue(OrderDiscountApplied::fromPayload($event->toPayload())->discount->equals($discount));
    }

    #[Test]
    public function orderPlacedCarriesTheFrozenAmountDueAndInstant(): void
    {
        $event = new OrderPlaced(new OrderTotals(Money::of('42.00', 'GBP'), []), Instant::of(1_750_000_000));

        self::assertSame(
            [
                'amount_due' => ['amount' => '42.00', 'currency' => 'GBP'],
                'taxes' => [],
                'placed_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $restored = OrderPlaced::fromPayload($event->toPayload());
        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo($restored->totals->amountDue));
        self::assertSame([], $restored->totals->taxes);
        self::assertTrue(Instant::of(1_750_000_000)->isEqualTo($restored->placedAt));
    }

    #[Test]
    public function anOrderPlacedPayloadWithNoTaxesKeyIsMalformed(): void
    {
        $this->expectException(CoercionException::class);

        OrderPlaced::fromPayload([
            'amount_due' => ['amount' => '42.00', 'currency' => 'GBP'],
            'placed_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ]);
    }

    #[Test]
    public function orderPlacedCarriesTheTaxBreakdownSoTheLedgerCanSplitTheEntry(): void
    {
        $event = new OrderPlaced(new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]), Instant::of(1_750_000_000));

        self::assertSame(
            [
                'amount_due' => ['amount' => '126.00', 'currency' => 'GBP'],
                'taxes' => [
                    ['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']],
                    ['code' => 'VAT_RED', 'amount' => ['amount' => '6.00', 'currency' => 'GBP']],
                ],
                'placed_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $restored = OrderPlaced::fromPayload($event->toPayload());

        self::assertCount(2, $restored->totals->taxes);
        self::assertSame('VAT_STD', $restored->totals->taxes[0]->code);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($restored->totals->taxes[0]->amount));
        self::assertSame('VAT_RED', $restored->totals->taxes[1]->code);
        self::assertTrue(Money::of('6.00', 'GBP')->isEqualTo($restored->totals->taxes[1]->amount));
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($restored->totals->netOfTax()));
    }

    #[Test]
    public function orderPaymentDeadlineSetCarriesTheDeadlineIdAndInstant(): void
    {
        $event = new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-1'), Instant::of(1_750_000_500));

        self::assertSame(
            ['deadline_id' => 'dl-1', 'deadline_at' => ['second' => 1_750_000_500, 'nano' => 0]],
            $event->toPayload(),
        );

        $restored = OrderPaymentDeadlineSet::fromPayload($event->toPayload());
        self::assertTrue($restored->deadlineId->equals(DeadlineId::fromString('dl-1')));
        self::assertTrue(Instant::of(1_750_000_500)->isEqualTo($restored->deadlineAt));
    }

    #[Test]
    public function orderExpiredCarriesTheInstant(): void
    {
        $event = new OrderExpired(Instant::of(1_750_000_900));

        self::assertSame(['expired_at' => ['second' => 1_750_000_900, 'nano' => 0]], $event->toPayload());
        self::assertTrue(Instant::of(1_750_000_900)->isEqualTo(OrderExpired::fromPayload(
            $event->toPayload(),
        )->expiredAt));
    }

    #[Test]
    public function orderMarkedPartiallyPaidCarriesTheAllocatedAmount(): void
    {
        $event = new OrderMarkedPartiallyPaid(Money::of('20.00', 'GBP'));

        self::assertSame(['amount_allocated' => ['amount' => '20.00', 'currency' => 'GBP']], $event->toPayload());
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo(OrderMarkedPartiallyPaid::fromPayload(
            $event->toPayload(),
        )->amountAllocated));
    }

    #[Test]
    public function orderMarkedPaidCarriesTheAllocatedAmount(): void
    {
        $event = new OrderMarkedPaid(Money::of('42.00', 'GBP'));

        self::assertSame(['amount_allocated' => ['amount' => '42.00', 'currency' => 'GBP']], $event->toPayload());
        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo(OrderMarkedPaid::fromPayload(
            $event->toPayload(),
        )->amountAllocated));
    }

    #[Test]
    public function orderMarkedPartiallyRefundedCarriesTheRefundedAmount(): void
    {
        $event = new OrderMarkedPartiallyRefunded(Money::of('10.00', 'GBP'));

        self::assertSame(['amount_refunded' => ['amount' => '10.00', 'currency' => 'GBP']], $event->toPayload());
        self::assertTrue(Money::of('10.00', 'GBP')->isEqualTo(OrderMarkedPartiallyRefunded::fromPayload(
            $event->toPayload(),
        )->amountRefunded));
    }

    #[Test]
    public function orderMarkedRefundedCarriesTheRefundedAmount(): void
    {
        $event = new OrderMarkedRefunded(Money::of('42.00', 'GBP'));

        self::assertSame(['amount_refunded' => ['amount' => '42.00', 'currency' => 'GBP']], $event->toPayload());
        self::assertTrue(Money::of('42.00', 'GBP')->isEqualTo(OrderMarkedRefunded::fromPayload(
            $event->toPayload(),
        )->amountRefunded));
    }

    #[Test]
    public function orderNettedToCreditCarriesTheExcessAndTheTaxInsideItPerCode(): void
    {
        // Pinned byte for byte: `credit_amount` and `taxes` are the same encodings
        // as `billing.order.placed`'s `amount_due` and `taxes`, and a stored stream is
        // permanent. The sign of each code survives — negative is tax still owed.
        $event = new OrderNettedToCredit(new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-6.00', 'GBP')),
        ]));

        self::assertSame(
            [
                'credit_amount' => ['amount' => '126.00', 'currency' => 'GBP'],
                'taxes' => [
                    ['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']],
                    ['code' => 'VAT_RED', 'amount' => ['amount' => '-6.00', 'currency' => 'GBP']],
                ],
            ],
            $event->toPayload(),
        );

        $restored = OrderNettedToCredit::fromPayload($event->toPayload())->credit;

        self::assertTrue(Money::of('126.00', 'GBP')->isEqualTo($restored->amountDue));
        self::assertCount(2, $restored->taxes);
        self::assertSame('VAT_STD', $restored->taxes[0]->code);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($restored->taxes[0]->amount));
        self::assertSame('VAT_RED', $restored->taxes[1]->code);
        self::assertTrue(Money::of('-6.00', 'GBP')->isEqualTo($restored->taxes[1]->amount));
        self::assertTrue(Money::of('112.00', 'GBP')->isEqualTo($restored->netOfTax()));
    }

    #[Test]
    public function orderNettedToCreditPinsAnUntaxedCreditAsAnEmptyBreakdown(): void
    {
        $event = new OrderNettedToCredit(new OrderTotals(Money::of('10.00', 'GBP'), []));

        self::assertSame(
            ['credit_amount' => ['amount' => '10.00', 'currency' => 'GBP'], 'taxes' => []],
            $event->toPayload(),
        );
        self::assertSame([], OrderNettedToCredit::fromPayload($event->toPayload())->credit->taxes);
    }

    #[Test]
    public function orderNettedToCreditRefusesAPayloadWithoutItsTaxBreakdown(): void
    {
        // Unlike `billing.order.placed`, this event never existed without `taxes`, so there
        // is no legacy shape to tolerate: a missing breakdown is corruption, and
        // decoding it as untaxed would silently drop tax the consumer must relieve.
        $this->expectException(CoercionException::class);

        OrderNettedToCredit::fromPayload(['credit_amount' => ['amount' => '10.00', 'currency' => 'GBP']]);
    }

    /**
     * @param class-string<SerializablePayload> $eventClass
     */
    #[Test]
    #[DataProvider('emptyPayloadEvents')]
    public function markerEventsHaveAnEmptyPayloadAndReconstruct(string $eventClass): void
    {
        $event = new $eventClass();

        self::assertSame([], $event->toPayload());
        self::assertInstanceOf($eventClass, $eventClass::fromPayload([]));
    }

    /**
     * @return iterable<string, array{class-string<SerializablePayload>}>
     */
    public static function emptyPayloadEvents(): iterable
    {
        yield 'suspended' => [OrderSettlementSuspended::class];
        yield 'resumed' => [OrderSettlementResumed::class];
        yield 'cancelled' => [OrderCancelled::class];
        yield 'marked unpaid' => [OrderMarkedUnpaid::class];
        yield 'completed' => [OrderCompleted::class];
    }

    #[Test]
    public function everyEventSerializesEndToEndUnderItsMappedName(): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            OrderingEventNames::MAP,
        )));

        foreach ($this->oneOfEachEvent() as $expectedName => $event) {
            $eventClass = $event::class;
            /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
            $serialized = $serializer->serializeMessage(new Message($event));

            self::assertSame(
                $expectedName,
                $serialized['headers'][Header::EVENT_TYPE] ?? null,
                "{$eventClass} must serialize under {$expectedName}.",
            );
            self::assertInstanceOf(
                $eventClass,
                $serializer->unserializePayload($serialized)->payload(),
                "{$expectedName} must resolve back to {$eventClass}.",
            );
        }
    }

    /**
     * @return iterable<non-empty-string, SerializablePayload>
     */
    private function oneOfEachEvent(): iterable
    {
        yield 'billing.order.drafted' => new OrderDrafted(
            CustomerId::fromString('c'),
            OrderOrigin::Checkout,
            Currency::of('GBP'),
        );
        yield 'billing.order.line_added' => new OrderLineAdded($this->line());
        yield 'billing.order.line_removed' => new OrderLineRemoved(LineId::fromString('l'));
        yield 'billing.order.line_credited' => new OrderLineCredited(
            LineId::fromString('l'),
            Money::of('1.00', 'GBP'),
            [],
            RelievingDocument::refund(RefundId::fromString('r'), LineId::fromString('l')),
        );
        yield 'billing.order.line_adjusted' => new OrderLineAdjusted($this->line());
        yield 'billing.order.discount_applied' => new OrderDiscountApplied(
            new DiscountSnapshot(None(), 'D', DiscountKind::Fixed, Money::of('1.00', 'GBP')),
        );
        yield 'billing.order.placed' => new OrderPlaced(new OrderTotals(
            Money::of('42.00', 'GBP'),
            [new TaxTotal('VAT_STD', Money::of('7.00', 'GBP'))],
        ), Instant::of(1));
        yield 'billing.order.netted_to_credit' => new OrderNettedToCredit(new OrderTotals(
            Money::of('10.00', 'GBP'),
            [new TaxTotal('VAT_STD', Money::of('1.00', 'GBP'))],
        ));
        yield 'billing.order.payment_deadline_set' => new OrderPaymentDeadlineSet(
            DeadlineId::fromString('d'),
            Instant::of(2),
        );
        yield 'billing.order.expired' => new OrderExpired(Instant::of(3));
        yield 'billing.order.settlement_suspended' => new OrderSettlementSuspended();
        yield 'billing.order.settlement_resumed' => new OrderSettlementResumed();
        yield 'billing.order.cancelled' => new OrderCancelled();
        yield 'billing.order.marked_partially_paid' => new OrderMarkedPartiallyPaid(Money::of('20.00', 'GBP'));
        yield 'billing.order.marked_paid' => new OrderMarkedPaid(Money::of('42.00', 'GBP'));
        yield 'billing.order.marked_partially_refunded' => new OrderMarkedPartiallyRefunded(Money::of('10.00', 'GBP'));
        yield 'billing.order.marked_refunded' => new OrderMarkedRefunded(Money::of('42.00', 'GBP'));
        yield 'billing.order.marked_unpaid' => new OrderMarkedUnpaid();
        yield 'billing.order.completed' => new OrderCompleted();
    }

    private function line(): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Widget',
            1,
            Money::of('42.00', 'GBP'),
            [],
            [],
            Money::of('42.00', 'GBP'),
        );
    }
}
