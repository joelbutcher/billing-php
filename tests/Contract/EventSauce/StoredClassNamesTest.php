<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderStatementEventNames;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\ClassNameMaps;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Infra\Shared\AggregateRootNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Iter;

/**
 * The guarantee that stored messages keep naming the same classes.
 *
 * Besides the event type, EventSauce writes two more class names into every stored message: the
 * aggregate-root id type (so a serializer can rebuild the id) and the aggregate type. Each name
 * below must survive byte-for-byte for the life of the data. Do not edit one here to make a change
 * pass: a class that means something new gets a new name, added alongside.
 */
#[CoversClass(IdentifierNames::class)]
#[CoversClass(ClassNameMaps::class)]
#[CoversClass(EventNames::class)]
final class StoredClassNamesTest extends TestCase
{
    /**
     * @return iterable<non-empty-string, array{non-empty-string, class-string<AggregateRootId>}>
     */
    public static function pinnedIdentifierNames(): iterable
    {
        yield 'billing.order_id' => ['billing.order_id', OrderId::class];
        yield 'billing.payment_id' => ['billing.payment_id', PaymentId::class];
        yield 'billing.refund_id' => ['billing.refund_id', RefundId::class];
        yield 'billing.allocation_id' => ['billing.allocation_id', AllocationId::class];
        yield 'billing.customer_balance_id' => ['billing.customer_balance_id', CustomerBalanceId::class];
        yield 'billing.ledger_id' => ['billing.ledger_id', LedgerId::class];
        yield 'billing.lender_advance_id' => ['billing.lender_advance_id', LenderAdvanceId::class];
        yield 'billing.settlement_id' => ['billing.settlement_id', SettlementId::class];
        yield 'billing.lender_statement_id' => ['billing.lender_statement_id', LenderStatementId::class];
        yield 'billing.agency_placement_id' => [
            'billing.agency_placement_id',
            AgencyPlacementId::class,
        ];
        yield 'billing.principal_terms_id' => ['billing.principal_terms_id', PrincipalTermsId::class];
    }

    /**
     * @return iterable<non-empty-string, array{non-empty-string, class-string}>
     */
    public static function pinnedAggregateRootNames(): iterable
    {
        yield 'billing.order' => ['billing.order', Order::class];
        yield 'billing.payment' => ['billing.payment', Payment::class];
        yield 'billing.refund' => ['billing.refund', Refund::class];
        yield 'billing.allocation' => ['billing.allocation', Allocation::class];
        yield 'billing.customer_balance' => ['billing.customer_balance', CustomerBalance::class];
        yield 'billing.ledger' => ['billing.ledger', Ledger::class];
        yield 'billing.lender_advance' => ['billing.lender_advance', LenderAdvance::class];
        yield 'billing.lender_statement' => ['billing.lender_statement', LenderStatement::class];
        yield 'billing.settlement' => ['billing.settlement', Settlement::class];
        yield 'billing.agency_placement' => [
            'billing.agency_placement',
            AgencyPlacement::class,
        ];
        yield 'billing.principal_terms' => ['billing.principal_terms', PrincipalTerms::class];
    }

    /**
     * @return iterable<non-empty-string, array{non-empty-string, class-string}>
     */
    public static function everyStoredName(): iterable
    {
        foreach (BillingClassNames::map() as $class => $name) {
            yield $name => [$name, $class];
        }
    }

    #[Test]
    public function theIdentifierMapHoldsExactlyThePinnedNames(): void
    {
        $expected = [];

        foreach (self::pinnedIdentifierNames() as [$name, $class]) {
            $expected[$class] = $name;
        }

        self::assertSame($expected, IdentifierNames::MAP);
    }

    #[Test]
    public function theAggregateRootMapHoldsExactlyThePinnedNames(): void
    {
        $expected = [];

        foreach (self::pinnedAggregateRootNames() as [$name, $class]) {
            $expected[$class] = $name;
        }

        self::assertSame($expected, AggregateRootNames::MAP);
    }

    #[Test]
    #[DataProvider('pinnedIdentifierNames')]
    #[DataProvider('pinnedAggregateRootNames')]
    public function theInflectorWritesEachIdAndAggregateRootUnderItsPinnedName(string $name, string $class): void
    {
        $inflector = BillingClassNames::inflector();

        self::assertSame($name, $inflector->classNameToType($class));
        self::assertSame($class, $inflector->typeToClassName($name));
    }

    #[Test]
    #[DataProvider('everyStoredName')]
    public function theInflectorRoundTripsEveryStoredClass(string $name, string $class): void
    {
        $inflector = BillingClassNames::inflector();

        self::assertSame($name, $inflector->classNameToType($class));
        self::assertSame($class, $inflector->typeToClassName($name));
    }

    #[Test]
    public function theMapIsEveryEventNameThenEveryIdThenEveryAggregateRoot(): void
    {
        $events = EventNames::merge(
            OrderingEventNames::MAP,
            PaymentsEventNames::MAP,
            RefundsEventNames::MAP,
            AllocationEventNames::MAP,
            CustomerBalanceEventNames::MAP,
            LedgerEventNames::MAP,
            LenderAdvanceEventNames::MAP,
            LenderStatementEventNames::MAP,
            SettlementEventNames::MAP,
        );

        self::assertSame([...$events, ...IdentifierNames::MAP, ...AggregateRootNames::MAP], BillingClassNames::map());
        self::assertCount(93, $events, 'docs/reference/event-names.md documents 93 events.');
        self::assertCount(93 + 11 + 11, Dict\unique(BillingClassNames::map()), 'No two classes share a stored name.');
    }

    #[Test]
    public function noIdOrAggregateRootNameCollidesWithAnEventName(): void
    {
        $eventNames = EventNames::merge(
            OrderingEventNames::MAP,
            PaymentsEventNames::MAP,
            RefundsEventNames::MAP,
            AllocationEventNames::MAP,
            CustomerBalanceEventNames::MAP,
            LedgerEventNames::MAP,
            LenderAdvanceEventNames::MAP,
            LenderStatementEventNames::MAP,
            SettlementEventNames::MAP,
        );

        foreach ([...IdentifierNames::MAP, ...AggregateRootNames::MAP] as $name) {
            self::assertFalse(Iter\contains($eventNames, $name), "{$name} is also an event name.");
        }
    }

    #[Test]
    public function addingAClassThatClaimsAPackageNameFailsFast(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Stored name "billing.order" is claimed by both');

        ClassNameMaps::merge(BillingClassNames::map(), [Checkout::class => 'billing.order']);
    }

    /**
     * @param class-string<AggregateRootId> $class
     */
    #[Test]
    #[DataProvider('pinnedIdentifierNames')]
    public function aSerializedMessageRebuildsItsAggregateRootIdFromThePinnedName(string $name, string $class): void
    {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());
        $id = $class::fromString('stream-1');

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message(new OrderExpired(Instant::of(1_750_000_000)), [
            Header::AGGREGATE_ROOT_ID => $id,
        ]));

        self::assertSame($name, $serialized['headers'][Header::AGGREGATE_ROOT_ID_TYPE] ?? null);
        self::assertSame('billing.order.expired', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $rebuilt = $serializer->unserializePayload($serialized)->aggregateRootId();

        self::assertInstanceOf($class, $rebuilt);
        self::assertSame('stream-1', $rebuilt->toString());
    }

    #[Test]
    public function theRepositoryStoresTheAggregateTypeUnderItsPinnedName(): void
    {
        $inflector = BillingClassNames::inflector();
        $messages = new InMemoryMessageRepository();
        $orderId = OrderId::fromString('order-1');

        /** @var EventSourcedAggregateRootRepository<Order> $repository */
        $repository = new EventSourcedAggregateRootRepository(Order::class, $messages, classNameInflector: $inflector);

        $repository->persist(Order::draft(
            new DraftOrder($orderId, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')),
        ));

        $types = [];

        foreach ($messages->retrieveAll($orderId) as $message) {
            $types[] = $message->header(Header::AGGREGATE_ROOT_TYPE);
        }

        self::assertSame(['billing.order'], $types);
    }
}
