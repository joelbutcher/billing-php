<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Event\AdvanceReturn;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\MutableVector;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;

#[CoversClass(LenderAdvanceFunded::class)]
#[CoversClass(LenderAdvanceCommissionRecorded::class)]
#[CoversClass(LenderAdvanceCommissionClawbackRecorded::class)]
#[CoversClass(LenderAdvanceClawbackRecorded::class)]
#[CoversClass(LenderAdvanceRefundedToLender::class)]
#[CoversClass(LenderAdvanceEndedEarly::class)]
final class LenderAdvanceEventsTest extends TestCase
{
    private static function ref(string $type): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), $type, "{$type}_1");
    }

    private static function at(): Instant
    {
        return Instant::of(1_750_000_000);
    }

    /**
     * @return Vector<OrderId>
     */
    private static function orders(): Vector
    {
        return new Vector([OrderId::fromString('order-1'), OrderId::fromString('order-2')]);
    }

    /**
     * @param VectorInterface<OrderId> $orders
     *
     * @return list<string>
     */
    private static function values(VectorInterface $orders): array
    {
        $values = [];

        foreach ($orders as $order) {
            $values[] = $order->value;
        }

        return $values;
    }

    #[Test]
    public function fundedRoundTripsEverythingASagaNeeds(): void
    {
        $event = new LenderAdvanceFunded(
            Provider::fromString('acme_lender'),
            self::orders(),
            Money::of('900.00', 'GBP'),
            self::ref('advance'),
            TransactionId::fromString('txn-adv'),
            self::at(),
        );

        self::assertSame(
            [
                'lender' => 'acme_lender',
                'order_ids' => ['order-1', 'order-2'],
                'amount' => ['amount' => '900.00', 'currency' => 'GBP'],
                'advance_ref' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'advance_1'],
                'transaction_id' => 'txn-adv',
                'funded_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $restored = LenderAdvanceFunded::fromPayload($event->toPayload());

        self::assertTrue($restored->lender->equals($event->lender));
        self::assertSame(['order-1', 'order-2'], self::values($restored->orderIds));
        self::assertTrue($restored->amount->isEqualTo($event->amount));
        self::assertTrue($restored->advanceRef->equals($event->advanceRef));
        self::assertTrue($restored->transactionId->equals($event->transactionId));
        self::assertTrue($restored->fundedAt->isEqualTo($event->fundedAt));
    }

    #[Test]
    public function commissionRoundTrips(): void
    {
        $event = new LenderAdvanceCommissionRecorded(
            TransactionId::fromString('txn-com'),
            Money::of('90.00', 'GBP'),
            self::ref('commission'),
            self::at(),
        );

        self::assertSame(
            [
                'transaction_id' => 'txn-com',
                'amount' => ['amount' => '90.00', 'currency' => 'GBP'],
                'commission_ref' => ['provider' => 'acme_lender', 'type' => 'commission', 'id' => 'commission_1'],
                'recorded_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $restored = LenderAdvanceCommissionRecorded::fromPayload($event->toPayload());

        self::assertSame($event->toPayload(), $restored->toPayload());
    }

    #[Test]
    public function commissionClawbackRoundTrips(): void
    {
        $event = new LenderAdvanceCommissionClawbackRecorded(
            TransactionId::fromString('txn-ccb'),
            Money::of('30.00', 'GBP'),
            self::ref('clawback'),
            self::at(),
        );

        self::assertSame(
            [
                'transaction_id' => 'txn-ccb',
                'amount' => ['amount' => '30.00', 'currency' => 'GBP'],
                'clawback_ref' => ['provider' => 'acme_lender', 'type' => 'clawback', 'id' => 'clawback_1'],
                'recorded_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $restored = LenderAdvanceCommissionClawbackRecorded::fromPayload($event->toPayload());

        self::assertSame($event->toPayload(), $restored->toPayload());
    }

    /**
     * @return iterable<string, array{AdvanceReturn&\EventSauce\EventSourcing\Serialization\SerializablePayload, array<string, mixed>}>
     */
    public static function returns(): iterable
    {
        yield 'clawback' => [
            new LenderAdvanceClawbackRecorded(
                TransactionId::fromString('txn-clw'),
                Money::of('400.00', 'GBP'),
                self::ref('clawback'),
                self::orders(),
                self::at(),
            ),
            [
                'transaction_id' => 'txn-clw',
                'amount' => ['amount' => '400.00', 'currency' => 'GBP'],
                'clawback_ref' => ['provider' => 'acme_lender', 'type' => 'clawback', 'id' => 'clawback_1'],
                'order_ids' => ['order-1', 'order-2'],
                'recorded_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
        ];
        yield 'refund to the lender' => [
            new LenderAdvanceRefundedToLender(
                TransactionId::fromString('txn-rtl'),
                Money::of('400.00', 'GBP'),
                [new TaxTotal('LEVY', Money::of('41.03', 'GBP'))],
                self::ref('refund'),
                self::orders(),
                self::at(),
            ),
            [
                'transaction_id' => 'txn-rtl',
                'gross' => ['amount' => '400.00', 'currency' => 'GBP'],
                'taxes' => [['code' => 'LEVY', 'amount' => ['amount' => '41.03', 'currency' => 'GBP']]],
                'refund_ref' => ['provider' => 'acme_lender', 'type' => 'refund', 'id' => 'refund_1'],
                'order_ids' => ['order-1', 'order-2'],
                'refunded_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
        ];
        yield 'early ending' => [
            self::endedEarly('400.00', '250.00'),
            [
                'refund_transaction_id' => 'txn-end-rtl',
                'clawback_transaction_id' => 'txn-end-clw',
                'taken' => ['amount' => '400.00', 'currency' => 'GBP'],
                'undone' => ['amount' => '250.00', 'currency' => 'GBP'],
                'undone_taxes' => [['code' => 'VAT', 'amount' => ['amount' => '41.67', 'currency' => 'GBP']]],
                'ending_ref' => ['provider' => 'acme_lender', 'type' => 'early_ending', 'id' => 'early_ending_1'],
                'reason' => 'cancelled',
                'order_ids' => ['order-1', 'order-2'],
                'ended_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
        ];
    }

    /**
     * @param VectorInterface<OrderId>|null $orders
     */
    private static function endedEarly(
        string $taken,
        string $undone,
        ?VectorInterface $orders = null,
    ): LenderAdvanceEndedEarly {
        return new LenderAdvanceEndedEarly(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            Money::of($taken, 'GBP'),
            Money::of($undone, 'GBP'),
            Money::of($undone, 'GBP')->isPositive() ? [new TaxTotal('VAT', Money::of('41.67', 'GBP'))] : [],
            self::ref('early_ending'),
            EndingReason::cancelled(),
            $orders ?? self::orders(),
            self::at(),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[Test]
    #[DataProvider('returns')]
    public function aReturnCarriesTheAdvancesOrdersAndRoundTrips(
        AdvanceReturn&\EventSauce\EventSourcing\Serialization\SerializablePayload $event,
        array $payload,
    ): void {
        self::assertSame($payload, $event->toPayload());
        // An early ending is identified by its refund transaction, which it stores under its own key.
        self::assertSame(
            $payload['transaction_id'] ?? $payload['refund_transaction_id'] ?? null,
            $event->transaction()->value,
        );
        self::assertTrue($event->returned()->isEqualTo(Money::of('400.00', 'GBP')));
        self::assertSame(['order-1', 'order-2'], self::values($event->orders()));
        self::assertTrue($event->returnedAt()->isEqualTo(self::at()));
        self::assertSame(
            match (true) {
                $event instanceof LenderAdvanceClawbackRecorded => AdvanceReturnKind::Clawback,
                $event instanceof LenderAdvanceEndedEarly => AdvanceReturnKind::EarlyEnding,
                default => AdvanceReturnKind::RefundToLender,
            },
            $event->kind(),
        );

        $restored = $event::fromPayload($payload);

        self::assertSame($payload, $restored->toPayload());
    }

    #[Test]
    public function everyEventNamingOrdersKeepsItsOwnCopyOfThem(): void
    {
        // An event is a fact: changing the vector it was built from must not rewrite it.
        $orders = new MutableVector([OrderId::fromString('order-1')]);
        $amount = Money::of('10.00', 'GBP');
        $id = TransactionId::fromString('txn-1');
        $events = [
            new LenderAdvanceFunded(
                Provider::fromString('acme_lender'),
                $orders,
                $amount,
                self::ref('advance'),
                $id,
                self::at(),
            ),
            new LenderAdvanceClawbackRecorded($id, $amount, self::ref('clawback'), $orders, self::at()),
            new LenderAdvanceRefundedToLender($id, $amount, [], self::ref('refund'), $orders, self::at()),
            self::endedEarly('10.00', '0.00', $orders),
        ];

        $orders->add(OrderId::fromString('order-2'));
        $orders->remove(0);

        foreach ($events as $event) {
            self::assertSame(['order-1'], self::values($event->orderIds));
        }
    }

    #[Test]
    public function anEarlyEndingSplitsWhatTheLenderTookIntoTheUndoneSaleAndWhatIsOwedAgain(): void
    {
        $event = self::endedEarly('500.00', '300.00');

        self::assertTrue($event->returned()->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($event->undone()->isEqualTo(Money::of('300.00', 'GBP')));
        self::assertTrue($event->owedAgain()->isEqualTo(Money::of('200.00', 'GBP')));
        self::assertTrue($event->reason()->equals(EndingReason::cancelled()));
    }

    #[Test]
    public function anEarlyEndingIsIdentifiedByItsRefundTransactionEvenWhenNothingIsUndone(): void
    {
        // The return saga keys every return on its transaction. An early ending carries two, and
        // the refund one is its identity whether or not a refund transaction is ever produced.
        $event = self::endedEarly('500.00', '0.00');

        self::assertSame('txn-end-rtl', $event->transaction()->value);
        self::assertSame('txn-end-clw', $event->clawbackTransactionId->value);
        self::assertTrue($event->owedAgain()->isEqualTo(Money::of('500.00', 'GBP')));
    }
}
