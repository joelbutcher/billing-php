<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PendingFunding;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(OrderSettlementProcess::class)]
#[CoversClass(OrderSettlementState::class)]
#[CoversClass(PendingFunding::class)]
#[CoversClass(FallbackPaymentMethodRequested::class)]
final class OrderSettlementProcessTest extends TestCase
{
    private const int PLACED_AT = 1_700_000_000;

    private const int WINDOW_SECONDS = 7 * 86_400;

    private const int DECIDED_AT = 1_700_000_000 + (3 * 86_400);

    private const string TYPE = 'order_settlement';

    private const string ORDER = 'order-1';

    private const string BALANCE = 'balance-1';

    private const string PAYMENT = 'pay-1';

    private const string DUE = '120.00';

    /** The order-stream version of the last suspension fact delivered. */
    private static int $orderVersion = 3;

    private static function process(): OrderSettlementProcess
    {
        self::$orderVersion = 3;

        return new OrderSettlementProcess(Duration::ofSeconds(self::WINDOW_SECONDS));
    }

    private static function order(): OrderId
    {
        return OrderId::fromString(self::ORDER);
    }

    private static function balance(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString(self::BALANCE);
    }

    private static function payment(): PaymentId
    {
        return PaymentId::fromString(self::PAYMENT);
    }

    /** The read side answering the balance-first question for this order. */
    private static function credit(string $available, string $balance = self::BALANCE): ProcessFacts
    {
        return ProcessFacts::forBalances(
            FactRequest::availableBalance(self::order()),
            new AvailableBalance(self::order(), CustomerBalanceId::fromString($balance), Money::of($available, 'GBP')),
        );
    }

    /** The read side answering the obligation question a funding fact needs. */
    private static function obligation(string $outstanding = self::DUE): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::outstanding(self::order()),
            new ObligationTarget(
                AllocationId::fromString('alloc-order-1'),
                self::order(),
                Money::of($outstanding, 'GBP'),
            ),
        );
    }

    private static function placedWith(
        OrderSettlementProcess $process,
        ?ProcessFacts $facts,
        string $amountDue = self::DUE,
        string $eventId = 'evt-placed',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(Money::of($amountDue, 'GBP'), []), Instant::of(self::PLACED_AT)),
            $eventId,
            self::order(),
            self::ORDER,
            $facts,
        ));
    }

    /** A started process that offered this much of the customer's own credit at placement. */
    private static function drawing(string $available = '40.00'): OrderSettlementProcess
    {
        $process = self::process();
        self::placedWith($process, self::credit($available));

        return $process;
    }

    private static function applied(
        OrderSettlementProcess $process,
        string $amount,
        string $eventId = 'evt-applied',
        ?CustomerBalanceId $stream = null,
        ?OrderId $order = null,
        ?ProcessFacts $facts = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder($order ?? self::order(), Money::of($amount, 'GBP')),
            $eventId,
            $stream ?? self::balance(),
            self::ORDER,
            $facts ?? self::obligation(),
        ));
    }

    private static function initiated(
        OrderSettlementProcess $process,
        MethodFamily $family = MethodFamily::Instant,
        ?string $funds = self::ORDER,
        ?PaymentId $payment = null,
        string $eventId = 'evt-initiated',
        ?ProcessFacts $facts = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentInitiated(
                $family,
                Money::of(self::DUE, 'GBP'),
                Provider::fromString('stripe'),
                $funds === null ? None() : Some(OrderId::fromString($funds)),
                None(),
            ),
            $eventId,
            $payment ?? self::payment(),
            self::ORDER,
            $facts,
        ));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function captured(
        OrderSettlementProcess $process,
        string $amount,
        string $gatewayEventId = 'gw-capture-1',
        ?PaymentId $payment = null,
        string $eventId = 'evt-captured',
        ?ProcessFacts $facts = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentCaptured(
                Money::of($amount, 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                $gatewayEventId,
                Instant::of(self::PLACED_AT + 60),
            ),
            $eventId,
            $payment ?? self::payment(),
            self::ORDER,
            $facts ?? self::obligation(),
        ));
    }

    /**
     * A started process whose balance draw was staged behind money that arrived early, and
     * whose early money has been placed and acknowledged — so only the draw is left owed.
     */
    private static function stagedDraw(): OrderSettlementProcess
    {
        $process = self::process();
        self::initiated($process);
        self::captured($process, '80.00');
        self::placedWith($process, self::obligation());
        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        return $process;
    }

    private static function instant(): PaymentInitiated
    {
        return new PaymentInitiated(
            MethodFamily::Instant,
            Money::of(self::DUE, 'GBP'),
            Provider::fromString('stripe'),
            Some(self::order()),
            None(),
        );
    }

    /** A started process following a one-shot payment for this order. */
    private static function charging(MethodFamily $family = MethodFamily::Instant): OrderSettlementProcess
    {
        $process = self::collecting();
        self::initiated($process, $family);

        return $process;
    }

    /** The Allocation stream saying what it did with one of this process's offers. */
    private static function recorded(
        OrderSettlementProcess $process,
        FundingSourceRef $source,
        string $amount,
        string $eventId = 'evt-allocated',
        ?AllocationId $stream = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded($source, Money::of($amount, 'GBP'), ObligationRef::forOrder(self::order())),
            $eventId,
            $stream ?? AllocationId::fromString('alloc-order-1'),
            self::ORDER,
        ));
    }

    private static function spilled(
        OrderSettlementProcess $process,
        FundingSourceRef $source,
        string $excess,
        string $eventId = 'evt-spilled',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationOverpaymentDetected($source, Money::of($excess, 'GBP')),
            $eventId,
            AllocationId::fromString('alloc-order-1'),
            self::ORDER,
        ));
    }

    private static function balanceSource(): FundingSourceRef
    {
        return FundingSourceRef::balanceApplication(self::BALANCE);
    }

    private static function failed(
        OrderSettlementProcess $process,
        ?PaymentId $payment = null,
        string $eventId = 'evt-failed',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentFailed(
                new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined.', false, None()),
                'gw-fail-1',
            ),
            $eventId,
            $payment ?? self::payment(),
            self::ORDER,
        ));
    }

    private static function markPaid(
        OrderSettlementProcess $process,
        string $eventId = 'evt-paid',
        ?ProcessFacts $facts = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderMarkedPaid(Money::of(self::DUE, 'GBP')),
            $eventId,
            self::order(),
            self::ORDER,
            $facts,
        ));
    }

    /** An order event after which the order can never need money again. */
    private static function finalised(
        OrderSettlementProcess $process,
        ?object $payload = null,
        string $eventId = 'evt-final',
        ?OrderId $stream = null,
        ?ProcessFacts $facts = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            $payload ?? new OrderCompleted(),
            $eventId,
            $stream ?? self::order(),
            self::ORDER,
            $facts,
        ));
    }

    /** The order was paid and has since been completed, so the flow itself has run out. */
    private static function closed(OrderSettlementProcess $process): void
    {
        self::markPaid($process);
        self::finalised($process);
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function finalOrderEvents(): iterable
    {
        yield 'completed' => [new OrderCompleted()];
        yield 'refunded' => [new OrderMarkedRefunded(Money::of(self::DUE, 'GBP'))];
        yield 'partially refunded' => [new OrderMarkedPartiallyRefunded(Money::of('20.00', 'GBP'))];
        yield 'expired' => [new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS))];
        yield 'cancelled' => [new OrderCancelled()];
    }

    private static function advance(): LenderAdvanceId
    {
        return LenderAdvanceId::fromString('advance-1');
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function funding(array $orders = [self::ORDER]): LenderAdvanceFunded
    {
        return new LenderAdvanceFunded(
            Provider::fromString('acme_lender'),
            new Vector(Vec\map($orders, static fn(string $id): OrderId => OrderId::fromString($id))),
            Money::of('120.00', 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
            TransactionId::fromString('txn-1'),
            Instant::of(self::PLACED_AT + (5 * 86_400)),
        );
    }

    /**
     * Placement as a runner really delivers it: with the balance question ANSWERED. The
     * answer here is an explicit zero — this customer holds no internal credit — which is a
     * resolved question, unlike the absent fact {@see self::placedWith()} can stand in for.
     */
    private static function placed(OrderSettlementProcess $process, string $eventId = 'evt-placed'): void
    {
        self::placedWith($process, self::credit('0.00'), eventId: $eventId);
    }

    /** Deliver the advance's funding to this order's process. */
    private static function fromAdvance(OrderSettlementProcess $process, object $payload, string $eventId): void
    {
        $process->handle(Delivery::of(self::TYPE, $payload, $eventId, self::advance(), self::ORDER));
    }

    /**
     * Deliver a fact the order recorded because you suspended or resumed its settlement, recorded
     * at `$at` on the stream of `$stream`, at order-stream `$version`. Left out, the version is
     * the next one after every fact delivered so far, as the order would record them.
     */
    private static function fromOrder(
        OrderSettlementProcess $process,
        object $payload,
        string $eventId,
        int $at = self::DECIDED_AT,
        string $stream = self::ORDER,
        ?int $version = null,
    ): void {
        self::$orderVersion = $version ?? (self::$orderVersion + 1);

        $process->handle(Delivery::of(
            self::TYPE,
            $payload,
            $eventId,
            OrderId::fromString($stream),
            self::ORDER,
            recordedAt: Instant::of($at),
            version: self::$orderVersion,
        ));
    }

    private static function collecting(): OrderSettlementProcess
    {
        $process = self::process();
        self::placed($process);

        return $process;
    }

    private static function suspended(): OrderSettlementProcess
    {
        $process = self::collecting();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        return $process;
    }

    #[Test]
    public function itIsStoredUnderItsStableProcessType(): void
    {
        self::assertSame('order_settlement', OrderSettlementProcess::type()->value);
    }

    #[Test]
    public function everySubscribedEventIsCorrelatedByTheCorrelationHeader(): void
    {
        $correlateBy = OrderSettlementProcess::correlateBy();

        self::assertSame(
            [
                OrderPlaced::class,
                OrderMarkedPaid::class,
                OrderCompleted::class,
                OrderMarkedRefunded::class,
                OrderMarkedPartiallyRefunded::class,
                OrderExpired::class,
                OrderCancelled::class,
                BalanceAppliedToOrder::class,
                BalanceShortfallRecorded::class,
                BalanceShortfallReleased::class,
                BalanceShortfallWrittenOff::class,
                PaymentInitiated::class,
                PaymentCaptured::class,
                PaymentFailed::class,
                AllocationRecorded::class,
                AllocationOverpaymentDetected::class,
                OrderSettlementSuspended::class,
                OrderSettlementResumed::class,
                LenderAdvanceFunded::class,
                DeadlineFired::class,
            ],
            Vec\keys($correlateBy),
        );

        foreach ($correlateBy as $header) {
            self::assertSame(MessageHeaders::CORRELATION_ID, $header);
        }
    }

    // ---------------------------------------------------- Facts it asks for --

    #[Test]
    public function itAsksNothingForAMessageThatMovesNoMoney(): void
    {
        self::assertTrue(self::process()->requires(new Message(self::funding()))->isNone());
    }

    #[Test]
    public function placementAsksWhatCreditThisOrderMayDrawOn(): void
    {
        $request = self::process()
            ->requires(new Message(
                new OrderPlaced(new OrderTotals(Money::of(self::DUE, 'GBP'), []), Instant::of(self::PLACED_AT)),
                [
                    Header::AGGREGATE_ROOT_ID => self::order(),
                ],
            ))
            ->expect('placement plans a balance-first draw');

        self::assertSame(FactKind::AvailableBalance, $request->kind);
        self::assertSame([self::ORDER], Vec\map($request->orders, static fn(OrderId $o): string => $o->value));
    }

    #[Test]
    public function aPlacementWithoutAnIdentityAsksNothing(): void
    {
        $placed = new OrderPlaced(new OrderTotals(Money::of(self::DUE, 'GBP'), []), Instant::of(self::PLACED_AT));

        self::assertTrue(self::process()->requires(new Message($placed))->isNone());
    }

    #[Test]
    public function aFundingFactAsksForTheOutstandingBoundOfThisOrdersObligation(): void
    {
        // OUTSTANDING, not per-source: both a balance application and a capture are money
        // IN, and a per-source figure would plan against money already allocated.
        $process = self::drawing();
        $request = $process->requires(new Message(new BalanceAppliedToOrder(self::order(), Money::of('40.00', 'GBP')), [
            Header::AGGREGATE_ROOT_ID => self::balance(),
        ]))->expect('a draw this process made needs its obligation');

        self::assertSame(FactKind::Outstanding, $request->kind);
        self::assertSame([self::ORDER], Vec\map($request->orders, static fn(OrderId $o): string => $o->value));
    }

    #[Test]
    public function itAsksNothingOnBehalfOfMoneyThatIsNotItsOwn(): void
    {
        // Captures broadcast to every instance in the workflow. A process that asked the read
        // side about each one would put one query per order on the projection for a payment
        // that funds a single order.
        $process = self::drawing();
        $capture = new Message(
            new PaymentCaptured(
                Money::of('80.00', 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                'gw-capture-1',
                Instant::of(self::PLACED_AT + 60),
            ),
            [Header::AGGREGATE_ROOT_ID => self::payment()],
        );
        $otherBalance = new Message(new BalanceAppliedToOrder(self::order(), Money::of('40.00', 'GBP')), [
            Header::AGGREGATE_ROOT_ID => CustomerBalanceId::fromString('balance-9'),
        ]);

        self::assertTrue($process->requires($capture)->isNone(), 'no payment funds this order yet');
        self::assertTrue($process->requires($otherBalance)->isNone(), 'a balance this order never drew on');

        self::initiated($process);

        self::assertTrue($process->requires($capture)->isSome(), 'now the payment is known to fund it');

        // The payment being one this order follows is not enough: only its CAPTURE brings
        // money. A decline on the very same stream moves none, so it puts no question either.
        $decline = new Message(
            new PaymentFailed(
                new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined.', false, None()),
                'gw-fail-1',
            ),
            [Header::AGGREGATE_ROOT_ID => self::payment()],
        );

        self::assertTrue($process->requires($decline)->isNone(), 'a decline brings no money');
    }

    // -------------------------------------------------------------- Routing --

    #[Test]
    public function anOrdersOwnEventsAddressThatOrdersProcessAlone(): void
    {
        $route = OrderSettlementProcess::route(new Message(
            new OrderPlaced(new OrderTotals(Money::of('120.00', 'GBP'), []), Instant::of(self::PLACED_AT)),
            [Header::AGGREGATE_ROOT_ID => self::order()],
        ));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::ORDER], $route->scopes);
    }

    #[Test]
    public function anOrderEventWithoutAnIdentityRoutesNowhere(): void
    {
        self::assertSame(
            ProcessRouteKind::None,
            OrderSettlementProcess::route(new Message(new OrderMarkedPaid(Money::of('120.00', 'GBP'))))->kind,
        );
    }

    #[Test]
    #[DataProvider('finalOrderEvents')]
    public function aFinalOrderEventAddressesThatOrdersProcessAlone(object $payload): void
    {
        $route = OrderSettlementProcess::route(new Message($payload, [Header::AGGREGATE_ROOT_ID => self::order()]));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::ORDER], $route->scopes);
        self::assertSame(ProcessRouteKind::None, OrderSettlementProcess::route(new Message($payload))->kind);
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function suspensionFacts(): iterable
    {
        yield 'suspended' => [new OrderSettlementSuspended()];
        yield 'resumed' => [new OrderSettlementResumed()];
    }

    #[Test]
    #[DataProvider('suspensionFacts')]
    public function aSuspensionFactAddressesThatOrdersProcessAlone(object $payload): void
    {
        $route = OrderSettlementProcess::route(new Message($payload, [Header::AGGREGATE_ROOT_ID => self::order()]));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::ORDER], $route->scopes);
        self::assertSame(ProcessRouteKind::None, OrderSettlementProcess::route(new Message($payload))->kind);
    }

    #[Test]
    public function anAdvanceFansOutToOneProcessPerOrderItPaysFor(): void
    {
        // An advance can pay for several orders, and each one's process has to stop waiting on
        // its own deadline for it.
        $route = OrderSettlementProcess::route(new Message(self::funding(['order-1', 'order-2', 'order-3'])));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame(['order-1', 'order-2', 'order-3'], $route->scopes);
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function eventsThatNameNoOrder(): iterable
    {
        yield 'deadline fired' => [
            new DeadlineFired(DeadlineId::fromString('deadline-1'), Instant::of(self::DECIDED_AT)),
        ];
        yield 'payment captured' => [
            new PaymentCaptured(
                Money::of('80.00', 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                'gw-capture-1',
                Instant::of(self::DECIDED_AT),
            ),
        ];
        // A decline is recorded on the payment stream and names no order — routing it nowhere
        // would leave a declined order's customer never asked for another way to pay.
        yield 'payment failed' => [
            new PaymentFailed(
                new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined.', false, None()),
                'gw-fail-1',
            ),
        ];
        // Allocation facts name a source and (for a record) an obligation, never the order's
        // process — and without them no offer this saga made could ever be acknowledged.
        yield 'allocation recorded' => [
            new AllocationRecorded(
                FundingSourceRef::capturedPayment(self::PAYMENT),
                Money::of('80.00', 'GBP'),
                ObligationRef::forOrder(self::order()),
            ),
        ];
        yield 'allocation overpayment detected' => [
            new AllocationOverpaymentDetected(
                FundingSourceRef::capturedPayment(self::PAYMENT),
                Money::of('8.00', 'GBP'),
            ),
        ];
    }

    #[Test]
    #[DataProvider('eventsThatNameNoOrder')]
    public function anEventThatNamesNoOrderReachesEveryProcessInTheWorkflow(object $payload): void
    {
        // These payloads carry no order, so the runner cannot know the scopes without
        // querying a projection. Each process checks identity for itself instead.
        self::assertSame(ProcessRouteKind::Workflow, OrderSettlementProcess::route(new Message($payload))->kind);
    }

    #[Test]
    public function aBalanceApplicationAddressesTheOrderItFunded(): void
    {
        // Recorded on the balance stream, but it names its order — so no fan-out is needed
        // and no instance has to guess whether a sibling order's draw was really its own.
        $route = OrderSettlementProcess::route(new Message(
            new BalanceAppliedToOrder(self::order(), Money::of('40.00', 'GBP')),
            [Header::AGGREGATE_ROOT_ID => self::balance()],
        ));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::ORDER], $route->scopes);
    }

    #[Test]
    public function aPaymentAddressesTheOrderItWasOpenedToFund(): void
    {
        $route = OrderSettlementProcess::route(new Message(
            new PaymentInitiated(
                MethodFamily::Instant,
                Money::of(self::DUE, 'GBP'),
                Provider::fromString('stripe'),
                Some(self::order()),
                None(),
            ),
            [Header::AGGREGATE_ROOT_ID => self::payment()],
        ));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::ORDER], $route->scopes);
    }

    #[Test]
    public function aStandalonePaymentReachesNoSettlementProcess(): void
    {
        // A top-up funds no order, so there is no obligation for a settlement saga to hold.
        $route = OrderSettlementProcess::route(new Message(
            new PaymentInitiated(
                MethodFamily::Instant,
                Money::of(self::DUE, 'GBP'),
                Provider::fromString('stripe'),
                None(),
                None(),
            ),
            [Header::AGGREGATE_ROOT_ID => self::payment()],
        ));

        self::assertSame(ProcessRouteKind::None, $route->kind);
    }

    #[Test]
    public function anUnsubscribedMessageRoutesNowhere(): void
    {
        self::assertSame(ProcessRouteKind::None, OrderSettlementProcess::route(new Message(new stdClass()))->kind);
    }

    // ------------------------------------------------------------ Placement --

    #[Test]
    public function placingAnOrderStartsCollectionUnderAPaymentDeadline(): void
    {
        $process = self::process();

        self::placed($process);

        $reaction = $process->reaction();

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
        self::assertCount(1, $reaction->commands());

        $addressed = $reaction->commands()[0];

        self::assertSame(self::ORDER, $addressed->target->toString());
        self::assertInstanceOf(SetPaymentDeadline::class, $addressed->command);
        self::assertTrue(
            $addressed->command->deadlineAt->isEqualTo(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
        );

        self::assertCount(1, $reaction->deadlines());

        $scheduled = $reaction->deadlines()[0];

        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->id()->equals($addressed->command->deadlineId));
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)));
    }

    #[Test]
    public function theArmedDeadlineFiresBackIntoTheSagaRatherThanStraightAtTheOrder(): void
    {
        // The defect this pins. Scheduling an `ExpireOrder` directly would have the scheduler
        // apply it without the saga ever seeing it — bypassing the staleness check entirely,
        // so a superseded or duplicated firing would expire an order that had been paid.
        $process = self::collecting();

        $scheduled = $process->reaction()->deadlines()[0];

        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertSame(self::ORDER, $scheduled->process->scope->unwrapOr(null), 'the firing returns here');
        self::assertTrue($scheduled->firing()->deadline->equals($scheduled->id()));

        // Nothing in the reaction commands the order to expire; only a validated firing does.
        foreach ($process->reaction()->commands() as $addressed) {
            self::assertNotInstanceOf(ExpireOrder::class, $addressed->command);
        }
    }

    #[Test]
    public function theDeadlineIdentityIsDerivedFromTheEventSoReplayReproducesIt(): void
    {
        $first = self::process();
        self::placed($first, 'evt-placed');
        $second = self::process();
        self::placed($second, 'evt-placed');

        self::assertSame(
            $first->state()->deadline->unwrapOr(null)?->value,
            $second->state()->deadline->unwrapOr(null)?->value,
        );
        self::assertSame('evt-placed#payment-deadline', $first->state()->deadline->unwrapOr(null)?->value);
    }

    #[Test]
    public function aRedeliveredPlacementNeitherRepeatsTheDeadlineNorChangesIt(): void
    {
        $process = self::collecting();
        $first = $process->state()->deadline->unwrapOr(null)?->value;

        self::placed($process, 'evt-placed-again');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($first, $process->state()->deadline->unwrapOr(null)?->value);
    }

    #[Test]
    public function aZeroObligationIsSettledAtPlacementWithNoDeadlineAndNoDraw(): void
    {
        // A credit note, or a downgrade invoice that netted to credit, places at zero.
        // Nothing ever allocates to a zero obligation, so an armed deadline could only
        // fire and expire an order that owes nothing.
        $process = self::process();

        self::placedWith($process, self::credit('40.00'), amountDue: '0.00');

        self::assertTrue($process->reaction()->isEmpty(), 'no deadline, no draw, nothing at all');
        self::assertSame(SettlementPhase::Complete, $process->state()->phase);
        self::assertTrue($process->state()->deadline->isNone());
        self::assertTrue($process->isComplete());
        self::assertSame(self::ORDER, $process->state()->order->unwrapOr(null)?->value);
    }

    #[Test]
    public function aSettledZeroObligationIsNeverExpiredAndIgnoresARedeliveredPlacement(): void
    {
        $process = self::process();
        self::placedWith($process, self::credit('40.00'), amountDue: '0.00');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired(
                DeadlineId::fromString('evt-placed#payment-deadline'),
                Instant::of(self::PLACED_AT + self::WINDOW_SECONDS),
            ),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::assertTrue($process->reaction()->isEmpty(), 'a deadline that was never armed expires nothing');

        self::placedWith($process, self::credit('40.00'), amountDue: '0.00', eventId: 'evt-placed-again');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aPennyOwedIsStillCollectedUnderADeadline(): void
    {
        $process = self::process();

        self::placedWith($process, self::credit('0.00'), amountDue: '0.01');

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
        self::assertCount(1, $process->reaction()->deadlines());
    }

    #[Test]
    public function aPlacementForAnotherOrderIsIgnored(): void
    {
        // Broadcast redelivery must never start this process on someone else's order.
        $process = self::process();

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(Money::of('999.00', 'GBP'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            OrderId::fromString('order-9'),
            self::ORDER,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function aPlacementWithoutAScopeCannotStartCollection(): void
    {
        $process = self::process();

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(Money::of('120.00', 'GBP'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
    }

    // --------------------------------------------- Balance-first collection --

    #[Test]
    public function placementSpendsTheCustomersOwnCreditBeforeAskingAGatewayForAnything(): void
    {
        $process = self::process();

        self::placedWith($process, self::credit('40.00'));

        $commands = $process->reaction()->commands();

        self::assertCount(2, $commands);
        self::assertInstanceOf(SetPaymentDeadline::class, $commands[0]->command);

        $draw = $commands[1];

        self::assertSame(self::BALANCE, $draw->target->toString(), 'addressed to the stream the facts named');
        self::assertInstanceOf(ApplyBalanceToOrder::class, $draw->command);
        self::assertSame(self::BALANCE, $draw->command->customerBalanceId->value);
        self::assertSame(self::ORDER, $draw->command->orderId->value);
        self::assertTrue($draw->command->amount->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertTrue($process->state()->offered->unwrapOr(null)?->isEqualTo(Money::of('40.00', 'GBP')) ?? false);
        self::assertSame(self::BALANCE, $process->state()->balance->unwrapOr(null)?->value);
        self::assertCount(1, $process->reaction()->deadlines(), 'the payment deadline is still armed');
    }

    #[Test]
    public function theDrawIsCappedByTheOrderAndByTheCreditAlike(): void
    {
        $rich = self::process();
        self::placedWith($rich, self::credit('500.00'));

        $poor = self::process();
        self::placedWith($poor, self::credit('40.00'));

        self::assertTrue($rich->state()->offered->unwrapOr(null)?->isEqualTo(Money::of(self::DUE, 'GBP')) ?? false);
        self::assertTrue($poor->state()->offered->unwrapOr(null)?->isEqualTo(Money::of('40.00', 'GBP')) ?? false);
    }

    /**
     * Answers that command no draw — but for two very different reasons, which is the whole
     * point of the flag they leave behind.
     *
     * @return iterable<non-empty-string, array{?ProcessFacts, bool}>
     */
    public static function factsThatFundNothing(): iterable
    {
        yield 'no facts at all' => [null, true];
        yield 'an answer to a different question' => [self::obligation(), true];
        yield 'an answer in another currency' => [
            ProcessFacts::forBalances(
                FactRequest::availableBalance(self::order()),
                new AvailableBalance(self::order(), self::balance(), Money::of('40.00', 'EUR')),
            ),
            true,
        ];
        yield 'an answer for another order' => [
            ProcessFacts::forBalances(
                FactRequest::availableBalance(OrderId::fromString('order-9')),
                new AvailableBalance(OrderId::fromString('order-9'), self::balance(), Money::of('40.00', 'GBP')),
            ),
            true,
        ];
        yield 'a customer who genuinely holds nothing' => [self::credit('0.00'), false];
    }

    #[Test]
    #[DataProvider('factsThatFundNothing')]
    public function anUnusableAnswerDrawsOnNoBalanceAndIsNotMistakenForZeroCredit(
        ?ProcessFacts $facts,
        bool $stillOwed,
    ): void {
        $process = self::process();

        self::placedWith($process, $facts);

        self::assertCount(1, $process->reaction()->commands(), 'only the payment deadline');
        self::assertInstanceOf(SetPaymentDeadline::class, $process->reaction()->commands()[0]->command);
        self::assertTrue($process->state()->offered->isNone());
        self::assertTrue($process->state()->balance->isNone());
        self::assertSame($stillOwed, $process->state()->drawOwed);
    }

    #[Test]
    public function anUnansweredPlacementPutsTheBalanceQuestionAgainOnTheNextMessage(): void
    {
        // Fail-closed means retried, not abandoned. `requires()` keeps asking for the balance
        // bound precisely because the debt is still on the books.
        $process = self::process();
        self::placedWith($process, null);

        $asked = $process->requires(new Message(self::instant(), [
            Header::AGGREGATE_ROOT_ID => self::payment(),
        ]))->expect('an unanswered draw is still owed');

        self::assertSame(FactKind::AvailableBalance, $asked->kind);
        self::assertFalse($process->isComplete(), 'a question this saga has not had answered holds it open');

        // Any later message will do — the debt is not waiting on a message of its own.
        self::initiated($process, facts: self::credit('40.00'));

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(ApplyBalanceToOrder::class, $commands[0]->command);
        self::assertTrue(
            $commands[0]->command->amount->isEqualTo(Money::of('40.00', 'GBP')),
            'nothing had been funded, so the whole order was the ceiling and the credit the cap',
        );
        self::assertFalse($process->state()->drawOwed);
    }

    #[Test]
    public function anOrderAnotherSourcePaidFirstIsNeverDrawnAgainst(): void
    {
        // The hole that fail-closed retention opened, and the limit of it. Holding an
        // unanswered draw open is right; putting it against an obligation that has since
        // settled is not — that debits the customer's credit for an order they no longer owe
        // anything on, which Allocation can only hand straight back as an overpayment.
        //
        // An intention is not money: there is nothing to account for and nothing to lose by
        // dropping it, which is exactly why it may be dropped where an issued offer may not.
        $process = self::process();
        self::placedWith($process, null);

        self::assertTrue($process->state()->drawOwed);

        self::markPaid($process);

        self::assertFalse($process->state()->drawOwed, 'a settled obligation carries no debt');

        // Even handed the credit outright, afterwards.
        self::markPaid($process, 'evt-paid-again', self::credit('40.00'));

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue($process->state()->offered->isNone());
        self::assertFalse($process->state()->isHoldingFunding());
    }

    #[Test]
    public function anExpiredOrderIsNeverDrawnAgainstEither(): void
    {
        // Same rule, same reason: an order nobody is going to pay is not one to spend the
        // customer's credit on.
        $process = self::process();
        self::placedWith($process, null);
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
            self::credit('40.00'),
        ));

        self::assertFalse($process->state()->drawOwed);
        self::assertCount(1, $process->reaction()->commands());
        self::assertInstanceOf(ExpireOrder::class, $process->reaction()->commands()[0]->command);
    }

    #[Test]
    public function anOfferIssuedBeforeSettlementIsStillAccountedAndSpilled(): void
    {
        // The other side of issued-versus-unissued. This draw was COMMANDED before another
        // source paid the order, so the credit really does leave the balance — and it must
        // still reach the obligation, where Allocation caps at nothing remaining and hands the
        // whole of it back as the overpayment fact a consumer routes onward.
        $process = self::drawing('40.00');

        self::assertTrue($process->state()->offered->isSome(), 'issued, not merely owed');

        self::closed($process);

        self::assertTrue($process->state()->offered->isSome(), 'settlement does not cancel it');
        self::assertFalse($process->isComplete());

        self::applied($process, '40.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertSame(FundingSourceKind::BalanceApplication, $commands[0]->command->source->kind);
        self::assertFalse($process->isComplete(), 'the stream has not answered yet');

        self::spilled($process, self::balanceSource(), '40.00');

        self::assertTrue($process->isComplete());
    }

    /**
     * @return iterable<non-empty-string, array{?ProcessFacts}>
     */
    public static function answersThatLeaveAStagedDrawOwed(): iterable
    {
        yield 'nothing resolved' => [null];
        yield 'another currency' => [
            ProcessFacts::forBalances(
                FactRequest::availableBalance(self::order()),
                new AvailableBalance(self::order(), self::balance(), Money::of('40.00', 'EUR')),
            ),
        ];
    }

    #[Test]
    #[DataProvider('answersThatLeaveAStagedDrawOwed')]
    public function aStagedDrawSurvivesAMessageThatFailedToAnswerIt(?ProcessFacts $facts): void
    {
        // Same rule on the staged path. Clearing the debt on a message that never answered
        // would lose the draw for good — the failure mode the staging exists to prevent.
        $process = self::stagedDraw();

        self::initiated($process, payment: PaymentId::fromString('pay-2'), eventId: 'evt-initiated-2', facts: $facts);

        self::assertTrue($process->state()->drawOwed);
        self::assertTrue($process->state()->offered->isNone());
    }

    #[Test]
    public function aStagedDrawDoesNotCountMoneyItIsStillHoldingAsAbsent(): void
    {
        // The order is placed with the balance question unanswered, so a draw is staged. A capture
        // then arrives, and because `awaiting` is empty `requires()` still asks for the BALANCE —
        // so the capture is held, not placed, and `movements` stays empty.
        //
        // `funded()` sums movements only, and the draw guard checked only `hasUnaccountedMovement()`,
        // so the remainder was computed as though the capture had never arrived: the customer's
        // credit was offered for the WHOLE order while £80 of card money sat held.
        $process = self::process();
        self::placedWith($process, null);
        self::assertTrue($process->state()->drawOwed, 'Arrange: the draw must be staged.');

        self::initiated($process);
        self::captured($process, '80.00', facts: self::credit('500.00'));

        self::assertNotSame([], $process->state()->awaiting, 'Arrange: the capture must be held, not placed.');

        $drawn = [];

        foreach ($process->reaction()->commands() as $addressed) {
            if (!$addressed->command instanceof ApplyBalanceToOrder) {
                continue;
            }

            $drawn[] = $addressed->command->amount->getAmount()->__toString();
        }

        self::assertSame([], $drawn, 'Money the process is still holding is not absent: it must not draw yet.');
        self::assertTrue($process->state()->drawOwed, 'The debt stands until the held money has been placed.');
    }

    #[Test]
    public function aDeferredStagedDrawResolvesAgainstWhatWasActuallyRecorded(): void
    {
        // Deferring must not strand the draw. `requires()` gives held money top priority, so the
        // next message asks the OUTSTANDING question, the capture is placed, and once the stream
        // has recorded it the draw resolves against a real figure — £40 of credit for a £120 order
        // an £80 capture has already covered, not £120.
        $process = self::process();
        self::placedWith($process, null);
        self::initiated($process);
        self::captured($process, '80.00', facts: self::credit('500.00'));
        self::assertNotSame([], $process->state()->awaiting, 'Arrange: the capture is held.');

        // A later message carrying the obligation answer lets the held money be placed.
        self::initiated(
            $process,
            payment: PaymentId::fromString('pay-2'),
            eventId: 'evt-initiated-2',
            facts: self::obligation(),
        );
        self::assertSame([], $process->state()->awaiting, 'The held money must have been offered.');

        // The stream records it, and the draw is then computed on what actually landed.
        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00', 'evt-allocated-1');
        self::initiated(
            $process,
            payment: PaymentId::fromString('pay-3'),
            eventId: 'evt-initiated-3',
            facts: self::credit('500.00'),
        );

        $drawn = [];

        foreach ($process->reaction()->commands() as $addressed) {
            if (!$addressed->command instanceof ApplyBalanceToOrder) {
                continue;
            }

            $drawn[] = $addressed->command->amount->getAmount()->__toString();
        }

        self::assertSame(['40.00'], $drawn, 'The draw must cover only the remainder the capture did not.');
        self::assertFalse($process->state()->drawOwed, 'The debt is settled once the draw is made.');
    }

    #[Test]
    public function aStagedDrawIsSettledByAValidAnswerOfNoCreditAtAll(): void
    {
        // The other half of the rule: a customer who genuinely holds nothing has answered,
        // and the process must not hold itself open waiting for credit that does not exist.
        $process = self::stagedDraw();

        self::initiated(
            $process,
            payment: PaymentId::fromString('pay-2'),
            eventId: 'evt-initiated-2',
            facts: self::credit('0.00'),
        );

        self::assertFalse($process->state()->drawOwed);
        self::assertTrue($process->state()->offered->isNone());

        foreach ($process->reaction()->commands() as $addressed) {
            self::assertNotInstanceOf(ApplyBalanceToOrder::class, $addressed->command);
        }
    }

    #[Test]
    public function aRedeliveredPlacementDrawsOnTheBalanceOnlyOnce(): void
    {
        // At-least-once delivery. A second draw would take the customer's credit twice for
        // one order — and the read side, answering afresh, would happily bound it again.
        $process = self::drawing('40.00');

        self::placedWith($process, self::credit('40.00'), eventId: 'evt-placed-again');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->offered->unwrapOr(null)?->isEqualTo(Money::of('40.00', 'GBP')) ?? false);
    }

    #[Test]
    public function creditThatCameOffTheBalanceIsAllocatedLikeAnyOtherFunding(): void
    {
        $process = self::drawing('40.00');

        self::applied($process, '40.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertSame(FundingSourceKind::BalanceApplication, $commands[0]->command->source->kind);
        self::assertSame(
            self::BALANCE,
            $commands[0]->command->source->reference,
            'keyed on the stream, so a later reversal can name the money it must undo',
        );
        self::assertSame([], $process->reaction()->notifications(), 'the draw landed in full');
    }

    #[Test]
    public function theAmountAllocatedIsTheOneTheBalanceRecordedNotTheOneItWasOffered(): void
    {
        // The aggregate is the authority on what it could actually spare. Allocating the
        // offer would move money that never left the balance.
        $process = self::drawing('40.00');

        self::applied($process, '25.00');

        $command = $process->reaction()->commands()[0]->command;

        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertTrue($command->offered->isEqualTo(Money::of('25.00', 'GBP')));
        self::assertTrue($command->capacity->funded->isEqualTo(Money::of('25.00', 'GBP')));
        self::assertTrue($command->capacity->alreadyAllocated->isZero());
    }

    #[Test]
    public function aBalanceThatCoveredLessThanItWasOfferedRaisesTheShortfallAsAFallbackRequest(): void
    {
        // The stale-over-offer tail. Whatever the balance could not cover still has to be
        // collected some other way, and from the customer's side that is the same event as
        // financing falling through — so it is the same hook.
        $process = self::drawing('40.00');

        self::applied($process, '25.00');

        $notifications = $process->reaction()->notifications();

        self::assertCount(1, $notifications);
        self::assertInstanceOf(FallbackPaymentMethodRequested::class, $notifications[0]);
        self::assertSame(self::ORDER, $notifications[0]->order->value);
        self::assertTrue(
            $notifications[0]->amountDue->isEqualTo(Money::of('15.00', 'GBP')),
            'the difference, not the whole offer',
        );
        self::assertTrue($notifications[0]->requestedAt->isEqualTo(Instant::of(Delivery::DEFAULT_RECORDED_AT)));
    }

    #[Test]
    public function aBalanceThatCoveredMoreThanItWasOfferedIsNoShortfall(): void
    {
        // Allocation is the authoritative cap and spills what will not fit; inventing a
        // shortfall here would ask the customer to pay for money that already arrived.
        $process = self::drawing('40.00');

        self::applied($process, '55.00');

        self::assertSame([], $process->reaction()->notifications());
    }

    #[Test]
    public function aRedeliveredApplicationAllocatesNothingASecondTime(): void
    {
        // Two genuine applications on one stream can carry equal amounts, so the envelope's
        // own identity — not the payload — is what tells a redelivery from a second draw.
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');

        self::applied($process, '40.00', 'evt-applied');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aSecondDrawOnTheSameBalanceIsNewMoneyAndNotAShortfall(): void
    {
        // The offer is spent once it has been answered. Measuring a later, unrelated
        // application against it would invent a shortfall out of a settled draw.
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');

        self::applied($process, '10.00', 'evt-applied-2');

        self::assertCount(1, $process->reaction()->commands());
        self::assertSame([], $process->reaction()->notifications());
        self::assertTrue($process->state()->offered->isNone());

        // And the FIRST of the two, redelivered after the second, is still recognised: every
        // application folded in is remembered, not only the latest.
        self::applied($process, '40.00', 'evt-applied');

        self::assertTrue($process->reaction()->isEmpty());
    }

    /**
     * @return iterable<non-empty-string, array{?CustomerBalanceId, ?OrderId}>
     */
    public static function applicationsThatAreNotOurs(): iterable
    {
        yield 'another customer balance stream' => [CustomerBalanceId::fromString('balance-9'), null];
        yield 'another order on our own stream' => [null, OrderId::fromString('order-9')];
    }

    #[Test]
    #[DataProvider('applicationsThatAreNotOurs')]
    public function anApplicationThatIsNotThisOrdersDrawIsIgnored(?CustomerBalanceId $stream, ?OrderId $order): void
    {
        // One balance stream funds many orders, and one customer may hold more than one
        // stream; allocating another draw here would fund this obligation with money that
        // was never taken for it.
        $process = self::drawing('40.00');

        self::applied($process, '40.00', 'evt-applied', $stream, $order);

        self::assertTrue($process->reaction()->isEmpty());
        // Not merely left unplaced for want of a bound: never taken on at all. Held, it would
        // go out on the next message that can name this order's stream — funding this
        // obligation with credit taken for somebody else.
        self::assertSame([], $process->state()->awaiting, 'not held as this order\'s money');
        self::assertTrue(
            $process->state()->offered->unwrapOr(null)?->isEqualTo(Money::of('40.00', 'GBP')) ?? false,
            'our own draw is still waiting for its own answer',
        );
    }

    #[Test]
    public function anApplicationArrivingBeforeAnyDrawWasMadeIsIgnored(): void
    {
        // Nothing was offered, so nothing on that stream is this process's to allocate.
        $process = self::collecting();

        self::applied($process, '40.00');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function anApplicationWithNoObligationAnswerIsHeldRatherThanDropped(): void
    {
        // The read model may simply be behind. The credit has left the customer's balance
        // either way, so it is taken on at first sight and held — dropping it and hoping for
        // a redelivery is a bet at-least-once does not cover, and the redelivery would now
        // be deduped anyway.
        $process = self::drawing('40.00');

        self::applied($process, '40.00', 'evt-applied', facts: ProcessFacts::none());

        self::assertTrue($process->reaction()->isEmpty());
        self::assertCount(1, $process->state()->awaiting);
        self::assertFalse($process->isComplete());

        // Any later message that can name the stream places it — here the redelivery, whose
        // own content is ignored as a duplicate.
        self::applied($process, '40.00', 'evt-applied');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function aBalanceDebitInFlightWhenTheOrderWasPaidIsStillAllocated(): void
    {
        // The defect this pins. A gateway capture can settle the order while the balance
        // debit this saga commanded is still on its way. The credit HAS left the customer's
        // balance, so refusing it here would leave real money on no obligation at all —
        // where offering it lets Allocation cap and spill it as the overpayment it is.
        $process = self::drawing('40.00');
        self::markPaid($process);

        self::applied($process, '40.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertSame(FundingSourceKind::BalanceApplication, $commands[0]->command->source->kind);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function creditAppliedByHandWhileThePaidOrderHasNoDrawOutstandingIsNotAllocated(): void
    {
        // The consumer applied stored credit itself after a reversal, on the very balance this
        // process drew on at placement. That application is the consumer's to allocate; taking
        // it on here as well would fund the order twice from one source.
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');
        self::recorded($process, self::balanceSource(), '40.00');
        self::markPaid($process);

        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
        self::assertFalse($process->state()->hasApplied(EventId::fromString('evt-applied-by-hand')));
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
    }

    #[Test]
    public function creditAppliedByHandWhileAnUnansweredDrawIsOutstandingIsNotAllocatedOrReportedShort(): void
    {
        // The placement draw was refused, which produces no fact, so it still reads as
        // outstanding when a card pays the order. A smaller application made by hand later is
        // not its answer: the balance applies exactly what it is asked for. Nor is it a
        // shortfall, because collection is over once the order is paid.
        $process = self::drawing('40.00');
        self::markPaid($process);

        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
        self::assertTrue(
            $process->state()->offered->unwrapOr(null)?->isEqualTo(Money::of('40.00', 'GBP')) ?? false,
            'the draw is still waiting for its own answer',
        );
    }

    #[Test]
    public function theAnswerToTheOwnDrawStillReachesThePaidOrderAfterAnApplicationByHand(): void
    {
        $process = self::drawing('40.00');
        self::markPaid($process);
        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::applied($process, '40.00', 'evt-applied');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertSame([], $process->reaction()->notifications());
        self::assertTrue($process->state()->offered->isNone());
    }

    #[Test]
    public function aProcessIsNotCompleteWhileTheBalanceItDrewOnHasNotAnswered(): void
    {
        // Reporting complete invites the runner to discard the state — and the state is what
        // knows where the in-flight debit has to go once it lands.
        $process = self::drawing('40.00');

        self::closed($process);

        self::assertTrue($process->state()->isSettled(), 'the flow itself has run out');
        self::assertFalse($process->isComplete(), 'but it is still holding a commanded draw');

        self::applied($process, '40.00');

        self::assertFalse($process->isComplete(), 'and now on the stream answering for it');

        self::recorded($process, self::balanceSource(), '40.00');

        self::assertTrue($process->isComplete());
    }

    // ------------------------------------------- One-shot gateway collection --

    #[Test]
    public function aOneShotCaptureIsAllocatedToTheOrdersObligation(): void
    {
        // The hole this closes. An instant charge has no authorization and no mandate, so
        // neither AuthCaptureProcess nor DirectDebitCollectionProcess ever starts for it —
        // before this, the happy path was the one path where captured money reached no
        // obligation at all.
        $process = self::charging();

        self::captured($process, '80.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('80.00', 'GBP')));
        self::assertTrue($commands[0]->command->source->equals(CapturedPaymentSource::of(self::payment())));
    }

    /**
     * @return iterable<non-empty-string, array{MethodFamily}>
     */
    public static function familiesAnotherSagaOwns(): iterable
    {
        yield 'auth-capture' => [MethodFamily::AuthCapture];
        yield 'mandate' => [MethodFamily::Mandate];
    }

    #[Test]
    #[DataProvider('familiesAnotherSagaOwns')]
    public function aCaptureAnotherSagaAlreadyOwnsIsNeverAllocatedTwice(MethodFamily $family): void
    {
        // An authorization's captures belong to AuthCaptureProcess, a mandate's to
        // DirectDebitCollectionProcess. Taking them here as well would fund the obligation
        // twice from one payment.
        $process = self::charging($family);

        self::captured($process, '80.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->funders);
    }

    /**
     * @return iterable<non-empty-string, array{?string}>
     */
    public static function paymentsThisOrderNeverOpened(): iterable
    {
        yield 'funding another order' => ['order-9'];
        yield 'funding no order at all' => [null];
    }

    #[Test]
    #[DataProvider('paymentsThisOrderNeverOpened')]
    public function aPaymentThatDoesNotFundThisOrderIsNotFollowed(?string $funds): void
    {
        $process = self::collecting();

        self::initiated($process, funds: $funds);

        self::assertSame([], $process->state()->funders);

        self::captured($process, '80.00');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aCaptureOnAPaymentThisOrderNeverOpenedIsIgnored(): void
    {
        // Captures broadcast to every instance in the workflow, so a sibling order's charge
        // is delivered here too — allocating it would fund this obligation from another
        // order's money.
        $process = self::charging();

        self::captured($process, '80.00', payment: PaymentId::fromString('pay-9'));

        self::assertTrue($process->reaction()->isEmpty());

        // Not taken on and merely waiting for a bound, either: the next message that can name
        // this order's stream must find nothing of the sibling's to offer.
        self::markPaid($process, 'evt-paid', self::obligation());

        self::assertSame([], $process->reaction()->commands());
    }

    #[Test]
    public function aRedeliveredCaptureIsOfferedOnlyOnce(): void
    {
        // A gateway resends webhooks, and its own event id is what makes the second
        // delivery cost nothing.
        $process = self::charging();
        self::captured($process, '80.00', 'gw-capture-1');

        self::captured($process, '80.00', 'gw-capture-1', eventId: 'evt-captured-again');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aSecondCaptureOnTheSamePaymentIsAllocatedToo(): void
    {
        $process = self::charging();
        self::captured($process, '50.00', 'gw-capture-1');

        self::captured($process, '30.00', 'gw-capture-2', eventId: 'evt-captured-2');

        $command = $process->reaction()->commands()[0]->command;

        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertTrue($command->offered->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertSame(
            [self::PAYMENT],
            $process->state()->terminated,
            'a funder is closed out once — the persisted state does not grow with every capture',
        );
    }

    #[Test]
    public function aRedeliveredInitiationDoesNotFollowThePaymentTwice(): void
    {
        $process = self::charging();

        self::initiated($process, eventId: 'evt-initiated-again');

        self::assertSame([self::PAYMENT], $process->state()->funders);
    }

    #[Test]
    public function aPaymentInitiatedBeforeItsOwnPlacementIsStillFollowed(): void
    {
        // The defect this pins. Delivery is unordered, and `billing.payment.initiated` is on another
        // stream — so it can easily beat this order's own `billing.order.placed`. Checking it against
        // state would discard the funder for good, and the capture that follows would then be
        // ignored as belonging to nobody. The process SCOPE is the order, and it is available
        // from the very first message.
        $process = self::process();

        self::initiated($process);

        self::assertSame([self::PAYMENT], $process->state()->funders);
    }

    #[Test]
    public function anInitiationDeliveredWithNoScopeIsFollowedByNobody(): void
    {
        // The scope is what answers "is this payment mine?". A delivery that carries none
        // cannot be attributed to this order, and following it would let any order's capture
        // fund this one.
        $process = self::collecting();

        $process->handle(Delivery::of(self::TYPE, self::instant(), 'evt-initiated', self::payment()));

        self::assertSame([], $process->state()->funders);
    }

    #[Test]
    public function everyCaptureHeldBeforePlacementIsOfferedOldestFirstSkippingOnlyThoseThatMovedNothing(): void
    {
        // Several funders can capture before their order's own `billing.order.placed` lands — a split
        // across cards, a retry after a zero-value capture. All of it is real money held at
        // once, and all of it goes out when the stream can be named: one empty capture is
        // skipped, never mistaken for the end of what is held.
        $process = self::process();

        foreach (['pay-1', 'pay-2', 'pay-3'] as $payment) {
            self::initiated($process, payment: PaymentId::fromString($payment), eventId: "evt-initiated-{$payment}");
        }

        self::captured($process, '0.00', 'gw-1', PaymentId::fromString('pay-1'), 'evt-captured-1');
        self::captured($process, '50.00', 'gw-2', PaymentId::fromString('pay-2'), 'evt-captured-2');
        self::captured($process, '30.00', 'gw-3', PaymentId::fromString('pay-3'), 'evt-captured-3');

        self::assertCount(3, $process->state()->awaiting, 'Arrange: no order yet, so everything is held.');

        self::placedWith($process, self::obligation());

        $offered = [];

        foreach ($process->reaction()->commands() as $addressed) {
            if (!$addressed->command instanceof AllocateFunding) {
                continue;
            }

            $offered[] = [$addressed->command->source->reference, (string) $addressed->command->offered->getAmount()];
        }

        self::assertSame([['pay-2', '50.00'], ['pay-3', '30.00']], $offered);
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function aCaptureThatOutranItsOwnPlacementIsHeldAndAllocatedWhenPlacementArrives(): void
    {
        // Never dropped in the hope of a redelivery: at-least-once promises ONE delivery, not
        // another one after the world has changed. The money is owned from first sight and
        // placed the moment its prerequisite lands.
        $process = self::process();
        self::initiated($process);

        self::captured($process, '80.00');

        self::assertTrue($process->reaction()->isEmpty(), 'no order, so no stream to offer it to yet');
        self::assertCount(1, $process->state()->awaiting);

        self::placedWith($process, self::obligation());

        $commands = $process->reaction()->commands();

        self::assertCount(2, $commands);
        self::assertInstanceOf(SetPaymentDeadline::class, $commands[0]->command);
        self::assertInstanceOf(AllocateFunding::class, $commands[1]->command);
        self::assertTrue($commands[1]->command->offered->isEqualTo(Money::of('80.00', 'GBP')));
        self::assertTrue($commands[1]->command->source->equals(CapturedPaymentSource::of(self::payment())));
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function placementYieldsTheBalanceBoundToMoneyThatAlreadyArrived(): void
    {
        $process = self::process();
        self::initiated($process);
        self::captured($process, '80.00');

        $request = $process->requires(new Message(
            new OrderPlaced(new OrderTotals(Money::of(self::DUE, 'GBP'), []), Instant::of(self::PLACED_AT)),
            [Header::AGGREGATE_ROOT_ID => self::order()],
        ))->expect('held money needs a stream');

        self::assertSame(FactKind::Outstanding, $request->kind);

        self::placedWith($process, self::obligation());

        self::assertTrue($process->state()->offered->isNone(), 'no balance was drawn on');

        foreach ($process->reaction()->commands() as $addressed) {
            self::assertNotInstanceOf(ApplyBalanceToOrder::class, $addressed->command);
        }
    }

    #[Test]
    public function heldMoneyGoesOutOnTheFirstMessageThatCanNameAStreamForIt(): void
    {
        // The prerequisite that was missing — a read model catching up — arrives without a
        // message of its own, so every subsequent message is a chance to place what is held.
        $process = self::charging();
        self::captured($process, '80.00', facts: ProcessFacts::none());

        self::assertCount(1, $process->state()->awaiting);

        // `requires()` asks for the obligation bound on ANY message while value is held, so
        // the runner resolves one here even though `billing.order.marked_paid` brings no money.
        self::markPaid($process, 'evt-paid', self::obligation('0.00'));

        self::assertCount(1, $process->reaction()->commands());
        self::assertInstanceOf(AllocateFunding::class, $process->reaction()->commands()[0]->command);
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function heldValueOfNothingIsNeverCommanded(): void
    {
        // Allocation rejects a non-positive offer, and a command that moves no money is noise
        // in the audit trail — but it must still stop being held.
        $process = self::charging();

        self::captured($process, '0.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function moneyAlreadyInFlightIsStillAllocatedWhileSettlementIsSuspended(): void
    {
        $process = self::charging();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        self::captured($process, '20.00');

        self::assertTrue($process->state()->suspended);
        self::assertCount(1, $process->reaction()->commands());
        self::assertInstanceOf(AllocateFunding::class, $process->reaction()->commands()[0]->command);
    }

    #[Test]
    public function aCaptureThatLandsAfterAnotherSourcePaidTheOrderIsStillAllocated(): void
    {
        // The defect this pins. Refusing it would leave a real gateway charge on no
        // obligation at all. Offered instead, Allocation caps at its own remaining and spills
        // the surplus as the overpayment fact a consumer routes onward — which is the whole
        // point of not letting a saga decide what an overpayment is.
        $process = self::charging();
        self::closed($process);

        self::captured($process, '80.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(CapturedPaymentSource::of(self::payment())));
        self::assertFalse($process->isComplete(), 'the stream has not said what it did with it');

        self::spilled($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function twoPaymentsSharingOneGatewayEventIdAreBothCollected(): void
    {
        // The defect this pins. An order-scoped process follows several payment streams — a
        // split across two cards, a retry after a failure — and a gateway event id is unique
        // only WITHIN one Payment aggregate. Keying the dedupe on it alone let the second
        // payment's capture look like a redelivery of the first: real money, never allocated,
        // with no fact anywhere recording that it was dropped.
        $second = PaymentId::fromString('pay-2');
        $process = self::charging();
        self::initiated($process, payment: $second, eventId: 'evt-initiated-2');

        self::captured($process, '50.00', 'gw-1');
        self::captured($process, '30.00', 'gw-1', payment: $second, eventId: 'evt-captured-2');

        $command = $process->reaction()->commands()[0]->command;

        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertTrue($command->offered->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($command->source->equals(CapturedPaymentSource::of($second)));
        self::assertSame(
            ['pay-1|gw-1', 'pay-2|gw-1'],
            $process->state()->collectedBy,
            'the pair is the identity, never the gateway id alone',
        );
    }

    #[Test]
    public function aPaidOrderStillFollowsAOneShotPayment(): void
    {
        // A chargeback or a clawback can take funding back after the order is paid, and the
        // customer's next card payment is what pays it again.
        $process = self::collecting();
        self::markPaid($process);

        self::initiated($process);

        self::assertSame([self::PAYMENT], $process->state()->funders);
    }

    #[Test]
    public function aClosedProcessFollowsNoFurtherPayment(): void
    {
        $process = self::collecting();
        self::closed($process);

        self::initiated($process);

        self::assertSame([], $process->state()->funders);
    }

    #[Test]
    public function aRedeliveredCaptureCannotBePlacedTwiceEvenWhileHeld(): void
    {
        // The redelivery resumes what is held — but it must not add its own copy of it, or
        // one capture would fund the obligation twice.
        $process = self::charging();
        self::captured($process, '80.00', facts: ProcessFacts::none());

        self::captured($process, '80.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('80.00', 'GBP')));
    }

    #[Test]
    public function balanceAndGatewayTogetherSettleOneOrderThroughOneMechanism(): void
    {
        $process = self::drawing('40.00');
        self::applied($process, '40.00');
        self::initiated($process);

        self::captured($process, '80.00');

        $command = $process->reaction()->commands()[0]->command;

        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertSame(FundingSourceKind::CapturedPayment, $command->source->kind);

        self::recorded($process, self::balanceSource(), '40.00', 'evt-allocated-balance');

        self::assertFalse($process->isComplete());

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00', 'evt-allocated-charge');
        self::closed($process);

        self::assertTrue($process->isComplete());
    }

    // ------------------------------------ Acknowledgement, and staying alive --

    #[Test]
    public function anOfferIsNotFinishedWithUntilTheStreamSaysWhatItDidWithIt(): void
    {
        // The defect this pins. `AllocateFunding` is a request, not an outcome. Clearing the
        // offer on emission leaves nothing to notice that Allocation capped it, rejected it
        // or never received it — and `billing.order.marked_paid` cannot fill that gap, because it
        // proves the ORDER settled, which any other source may have done.
        $process = self::charging();
        self::captured($process, '80.00');

        self::assertTrue($process->state()->hasUnaccountedMovement());

        self::closed($process);

        self::assertFalse($process->isComplete(), 'a final order says the order settled, not that OUR money landed');

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertFalse($process->state()->hasUnaccountedMovement());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function anOfferPartlyAppliedAndPartlySpilledIsAccountedByTheSumOfBoth(): void
    {
        // Exact accounting, never `>=`: an offer is explained by what landed plus what
        // spilled, and settling on either half alone would finish on money still in the air.
        $process = self::charging();
        self::captured($process, '80.00');

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '50.00');

        self::assertTrue($process->state()->hasUnaccountedMovement(), '30.00 is still unexplained');

        self::spilled($process, CapturedPaymentSource::of(self::payment()), '30.00');

        self::assertFalse($process->state()->hasUnaccountedMovement());
    }

    #[Test]
    public function aRedeliveredAllocationFactNeitherDoubleCountsNorSettlesEarly(): void
    {
        // Two genuine facts on one stream can carry equal amounts, so the envelope's own
        // identity is what tells a redelivery apart. Counting one twice would settle a
        // movement on money that moved once.
        $process = self::charging();
        self::captured($process, '80.00');
        self::recorded($process, CapturedPaymentSource::of(self::payment()), '50.00', 'evt-allocated');

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '50.00', 'evt-allocated');

        self::assertTrue($process->state()->hasUnaccountedMovement(), 'still 30.00 short, not 20.00 over');
    }

    #[Test]
    public function oneSourceBeingAnsweredForLeavesAnotherSourcesOfferOpen(): void
    {
        // A balance draw and a card capture fund one order through one stream, as two
        // movements. The stream answering for the card says nothing about the credit, and
        // finishing there would let the runner discard the only state that knows the balance
        // debit is still on its way.
        $process = self::drawing('40.00');
        self::applied($process, '40.00');
        self::initiated($process);
        self::captured($process, '80.00');
        self::closed($process);

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00', 'evt-allocated-charge');

        self::assertFalse($process->isComplete(), 'the balance draw has not been answered for');

        self::recorded($process, self::balanceSource(), '40.00', 'evt-allocated-balance');

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function anAllocationFactReachingAProcessThatOfferedNothingAcknowledgesNothing(): void
    {
        // Allocation facts broadcast to every instance in the workflow, including the many
        // that have never commanded a stream at all.
        $process = self::collecting();

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->movements);
    }

    /**
     * @return iterable<non-empty-string, array{FundingSourceRef, ?AllocationId}>
     */
    public static function factsThatAcknowledgeNothingOfOurs(): iterable
    {
        yield 'a source this process never offered from' => [FundingSourceRef::lenderAdvance('advance-1'), null];
        yield 'the same source on another stream' => [
            FundingSourceRef::capturedPayment(self::PAYMENT),
            AllocationId::fromString('alloc-order-9'),
        ];
    }

    #[Test]
    #[DataProvider('factsThatAcknowledgeNothingOfOurs')]
    public function anAllocationFactThatIsNotOursAcknowledgesNothing(
        FundingSourceRef $source,
        ?AllocationId $stream,
    ): void {
        // Allocation facts broadcast to the whole workflow, and one obligation is funded by
        // several sources — a lender advance lands on this very stream. Folding either in
        // would tick off an offer that has not been answered.
        $process = self::charging();
        self::captured($process, '80.00');

        self::recorded($process, $source, '80.00', 'evt-allocated', $stream);

        self::assertTrue($process->state()->hasUnaccountedMovement());
    }

    #[Test]
    public function aFollowedPaymentKeepsTheProcessLiveUntilItHasAnswered(): void
    {
        // The defect this pins. Another source can settle the order between `billing.payment.initiated`
        // and that payment's own capture. Reporting complete there invites the runner to
        // discard the instance, and the capture that follows is orphaned — it reaches a fresh,
        // empty process that has never heard of the payment.
        $process = self::charging();

        self::closed($process);

        self::assertTrue($process->state()->isSettled());
        self::assertTrue($process->state()->hasPendingFunder());
        self::assertFalse($process->isComplete(), 'a payment was opened for this order and has not answered');

        self::captured($process, '80.00');
        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertFalse($process->state()->hasPendingFunder());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aFailedFunderStopsBeingWaitedOnWithoutMovingAnyMoney(): void
    {
        // Nothing was collected, so there is nothing to place or to acknowledge — but the
        // gateway has answered, and that is what lets the process stop holding itself open.
        // The order is final, so the decline asks the customer for nothing.
        $process = self::charging();
        self::closed($process);

        self::failed($process);

        self::assertSame([], $process->reaction()->notifications());
        self::assertFalse($process->state()->hasPendingFunder());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aDeclinedFunderAsksTheCustomerForAnotherWayToPay(): void
    {
        $process = self::charging();

        self::failed($process);

        $notification = $process->reaction()->notifications()[0] ?? null;

        self::assertInstanceOf(FallbackPaymentMethodRequested::class, $notification);
        self::assertTrue($notification->order->equals(OrderId::fromString(self::ORDER)));
        self::assertTrue($notification->amountDue->isEqualTo(Money::of(self::DUE, 'GBP')));
    }

    #[Test]
    public function aDeclineWhilePaidRaisesNoFallback(): void
    {
        // Collection is over once the order is paid. A re-payment declined after a fall-back
        // still stops being waited on, but the notification would carry the order's frozen
        // total, which is wrong for a part-funded order, and the consumer has `billing.payment.failed`.
        $process = self::charging();
        self::markPaid($process);

        self::failed($process);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->hasPendingFunder());
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
    }

    #[Test]
    public function aRedeliveredDeclineAsksForAFallbackOnlyOnce(): void
    {
        // At-least-once delivery. Asking twice for one decline is a second dunning
        // cycle from the customer's side, not a retry.
        $process = self::charging();
        self::failed($process);

        self::failed($process);

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aFailureOnAPaymentThisOrderNeverFollowedChangesNothing(): void
    {
        $process = self::charging();

        self::failed($process, PaymentId::fromString('pay-9'));

        self::assertTrue($process->reaction()->isEmpty(), 'another order\'s decline asks this customer for nothing');
        self::assertTrue($process->state()->hasPendingFunder());
        self::assertFalse($process->state()->hasTerminated(PaymentId::fromString('pay-9')));
    }

    #[Test]
    public function eachOfTwoDeclinedFundersIsRememberedSoARedeliveryOfTheFirstAsksNothing(): void
    {
        // A retry after a decline is the commonest way an order comes to have two funders.
        // Both have answered, so neither is waited on — and the first decline, redelivered
        // after the second, is still recognised as one already reported.
        $second = PaymentId::fromString('pay-2');
        $process = self::charging();
        self::initiated($process, payment: $second, eventId: 'evt-initiated-2');
        self::failed($process);
        self::failed($process, $second, 'evt-failed-2');

        self::assertFalse($process->state()->hasPendingFunder(), 'both funders have answered');

        self::failed($process, eventId: 'evt-failed-again');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aDrawThatYieldedItsMessageToEarlyMoneyIsPutOnTheNextOne(): void
    {
        // The defect this pins. Placement can carry only one bound, and money already
        // collected has to have it — but the balance draw must not be lost with it, or an
        // order the customer had credit for is left underfunded for good.
        $process = self::process();
        self::initiated($process);
        self::captured($process, '80.00');
        self::placedWith($process, self::obligation());

        self::assertTrue($process->state()->drawOwed, 'staged, not skipped');
        self::assertFalse($process->isComplete());

        // The acknowledgement of the early capture is the message that carries the draw.
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                CapturedPaymentSource::of(self::payment()),
                Money::of('80.00', 'GBP'),
                ObligationRef::forOrder(self::order()),
            ),
            'evt-allocated',
            AllocationId::fromString('alloc-order-1'),
            self::ORDER,
            self::credit('500.00'),
        ));

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(ApplyBalanceToOrder::class, $commands[0]->command);
        self::assertTrue(
            $commands[0]->command->amount->isEqualTo(Money::of('40.00', 'GBP')),
            'the REMAINDER after the early capture — not the whole order all over again',
        );
        self::assertFalse($process->state()->drawOwed);
    }

    #[Test]
    public function aStagedDrawIsNotAttemptedOnAMessageAnsweringADifferentQuestion(): void
    {
        // Putting it against an obligation bound would read one figure as another. The debt
        // stands instead, and `requires()` asks for the balance bound again next time.
        $process = self::process();
        self::initiated($process);
        self::captured($process, '80.00');

        self::placedWith($process, self::obligation());

        self::assertTrue($process->state()->drawOwed);

        foreach ($process->reaction()->commands() as $addressed) {
            self::assertNotInstanceOf(ApplyBalanceToOrder::class, $addressed->command);
        }
    }

    #[Test]
    public function aStagedDrawWaitsForEveryEarlierOfferToBeAnsweredFirst(): void
    {
        // The remainder is derived from what the stream RECORDED. Drawing before the early
        // capture is acknowledged would compute it as though that money had never arrived,
        // and offer the customer's credit for a share of the order already paid.
        $process = self::process();
        self::initiated($process);
        self::captured($process, '80.00');
        self::placedWith($process, self::obligation());

        self::initiated(
            $process,
            payment: PaymentId::fromString('pay-2'),
            eventId: 'evt-initiated-2',
            facts: self::credit('500.00'),
        );

        self::assertTrue($process->state()->drawOwed, 'the capture is still unaccounted for');
        self::assertSame([], $process->reaction()->commands(), 'nothing drawn against an unknown remainder');
    }

    #[Test]
    public function aStagedDrawOnAnOrderEarlyMoneyAlreadyCoveredIsSimplyDropped(): void
    {
        // Nothing left to fund, so nothing left to owe — and drawing on the customer's credit
        // anyway would only spill straight back to it.
        $process = self::process();
        self::initiated($process);
        self::captured($process, self::DUE);
        self::placedWith($process, self::obligation());

        self::recorded($process, CapturedPaymentSource::of(self::payment()), self::DUE);

        self::assertFalse($process->state()->drawOwed);
        self::assertTrue($process->state()->offered->isNone());
    }

    // ----------------------------------------------------------- Suspension --

    #[Test]
    public function yourSuspensionStandsThePaymentDeadlineDownAndCommandsNothing(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        $reaction = $process->reaction();

        self::assertTrue($process->state()->suspended);
        self::assertSame(4, $process->state()->suspensionVersion);
        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertSame([], $reaction->commands(), 'the order already recorded the suspension you asked for');
        self::assertSame([], $reaction->notifications());
        self::assertCount(1, $reaction->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $reaction->deadlines()[0]);
        self::assertTrue($reaction->deadlines()[0]->id()->equals($deadline));
        self::assertTrue($process->state()->deadline->isNone());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aSuspensionRecordedOnAnotherOrderIsIgnored(): void
    {
        $process = self::collecting();

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', stream: 'order-9');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->suspended);
        self::assertSame(0, $process->state()->suspensionVersion);
    }

    #[Test]
    public function aRedeliveredSuspensionStandsNothingDownTwice(): void
    {
        $process = self::collecting();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->suspended);
    }

    #[Test]
    public function aSuspensionRedeliveredAfterTheResumeChangesNothing(): void
    {
        // S1, R1, then S1 again. Applied, the stale suspension would stand down the fresh
        // deadline of an order that is no longer suspended, and nothing would ever re-arm it.
        $process = self::collecting();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);
        $deadline = $process->state()->deadline->expect('the resume re-armed a deadline');

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->suspended);
        self::assertTrue(
            $process->state()->deadline->isSomeAnd(static fn(DeadlineId $held): bool => $held->equals($deadline)),
        );
    }

    #[Test]
    public function aResumeThatOvertakesItsSuspensionArmsAFreshDeadlineAndDropsTheLateSuspension(): void
    {
        // R1 before S1. The placement's deadline is stood down and a fresh one is armed from the
        // resume, so the order gets the whole window you gave it from the resume; the suspension
        // arriving late is older than the resume and changes nothing.
        $process = self::collecting();
        $placement = $process->state()->deadline->expect('placement always arms a deadline');

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);

        $reaction = $process->reaction();
        $fresh = $process->state()->deadline->expect('the resume armed a deadline');

        self::assertSame(5, $process->state()->suspensionVersion);
        self::assertFalse($fresh->equals($placement));
        self::assertCount(2, $reaction->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $reaction->deadlines()[0]);
        self::assertTrue($reaction->deadlines()[0]->id()->equals($placement));
        self::assertInstanceOf(ScheduleDeadline::class, $reaction->deadlines()[1]);
        self::assertTrue($reaction->deadlines()[1]->at->isEqualTo(Instant::of(self::DECIDED_AT
        + self::WINDOW_SECONDS)));

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->suspended);
        self::assertTrue(
            $process->state()->deadline->isSomeAnd(static fn(DeadlineId $held): bool => $held->equals($fresh)),
        );
    }

    #[Test]
    public function aRedeliveredResumeReproducesTheSameDeadlineIdentity(): void
    {
        // The deadline is derived from the resume's own event, so handling it again from the same
        // saved state arms exactly the same deadline.
        $first = self::collecting();
        $second = self::collecting();

        self::fromOrder($first, new OrderSettlementResumed(), 'evt-resumed', version: 5);
        self::fromOrder($second, new OrderSettlementResumed(), 'evt-resumed', version: 5);

        self::assertSame(
            $first->state()->deadline->unwrapOr(null)?->value,
            $second->state()->deadline->unwrapOr(null)?->value,
        );
    }

    #[Test]
    public function aResumeThatOvertakesItsSuspensionAfterTheDeadlineFiredStartsCollectingAgain(): void
    {
        // The deadline fired and the saga commanded the expiry, but the order had already recorded
        // your suspension and refused it. You then resumed, and the resume reaches the saga before
        // the suspension. The order is live and owed, so it is collected again from the resume;
        // the late suspension is older and changes nothing.
        $process = self::collecting();
        self::deadlineFired($process);

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->state()->suspended);
        self::assertTrue($process->state()->deadline->isSome());
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(ScheduleDeadline::class, $process->reaction()->deadlines()[0]);

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->deadline->isSome());
    }

    #[Test]
    public function anExpiryThatLandsAfterTheResumeStillClosesTheProcess(): void
    {
        // Had the order not been suspended when the expiry reached it, it expires: billing.order.expired
        // stands the fresh deadline down and closes the process as usual.
        $process = self::collecting();
        self::deadlineFired($process);
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);
        $fresh = $process->state()->deadline->expect('the resume armed a deadline');

        self::finalised($process, new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)));

        self::assertTrue($process->isComplete());
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $process->reaction()->deadlines()[0]);
        self::assertTrue($process->reaction()->deadlines()[0]->id()->equals($fresh));
    }

    #[Test]
    public function anOldResumeRedeliveredAfterALaterSuspensionReArmsNothing(): void
    {
        // S1, R1, S2, then R1 again. Applied, it would arm a deadline from R1's instant, which may
        // already have passed, and expire an order you have suspended.
        $process = self::collecting();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 4);
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended-2', version: 6);

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->suspended);
        self::assertTrue($process->state()->deadline->isNone());
    }

    #[Test]
    public function aFactAtAVersionAlreadyAppliedIsThatFactAgain(): void
    {
        // Two facts never share a position on one stream, so a fact at the version already
        // applied is a redelivery, whatever it says.
        $process = self::collecting();
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 5);

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', version: 5);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->suspended);
        self::assertTrue($process->state()->deadline->isSome());
    }

    #[Test]
    public function stateSavedBeforeSuspensionsWereTrackedRebuildsAsNeverSuspended(): void
    {
        $fresh = OrderSettlementState::fresh();
        $saved = new OrderSettlementState(
            SettlementPhase::Collecting,
            $fresh->order,
            $fresh->amountDue,
            $fresh->deadline,
            $fresh->balance,
            $fresh->offered,
            $fresh->applications,
            $fresh->funders,
            $fresh->collectedBy,
            $fresh->awaiting,
            $fresh->terminated,
            $fresh->allocation,
            $fresh->movements,
            $fresh->drawOwed,
        );

        self::assertFalse($saved->suspended);
        self::assertSame(0, $saved->suspensionVersion);
        self::assertFalse($fresh->suspended);
        self::assertSame(0, $fresh->suspensionVersion);
        self::assertTrue($saved->isNewerSuspensionFact(1));
        self::assertFalse($saved->isNewerSuspensionFact(0));
    }

    #[Test]
    public function aSuspensionBeforeThePlacementHoldsTheOrderFromTheStart(): void
    {
        $process = self::process();
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-early', version: 4);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
        self::assertTrue($process->state()->suspended);

        self::placed($process);

        self::assertSame([], $process->reaction()->deadlines());
        self::assertTrue($process->state()->deadline->isNone());
        self::assertTrue($process->state()->isStarted());
    }

    #[Test]
    public function aResumeBeforeThePlacementArmsNothingUntilThePlacementDoes(): void
    {
        $process = self::process();

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-early', version: 5);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());

        self::placed($process);

        self::assertCount(1, $process->reaction()->deadlines());
    }

    // --------------------------------------------------------------- Resume --

    #[Test]
    public function yourResumeReArmsTheDeadlineFromTheResumeAndAsksTheCustomerNothing(): void
    {
        $process = self::suspended();

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed');

        $reaction = $process->reaction();

        self::assertFalse($process->state()->suspended);
        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertCount(1, $reaction->commands(), 'the order already recorded the resume you asked for');

        $deadlineCommand = $reaction->commands()[0]->command;

        self::assertInstanceOf(SetPaymentDeadline::class, $deadlineCommand);
        self::assertTrue($deadlineCommand->deadlineAt->isEqualTo(Instant::of(self::DECIDED_AT + self::WINDOW_SECONDS)));
        self::assertTrue($deadlineCommand->deadlineId->equals($process->state()->deadline->expect('re-armed')));
        self::assertCount(1, $reaction->deadlines());
        self::assertInstanceOf(ScheduleDeadline::class, $reaction->deadlines()[0]);
        self::assertTrue($reaction->deadlines()[0]->at->isEqualTo(Instant::of(self::DECIDED_AT
        + self::WINDOW_SECONDS)));
        self::assertSame(
            [],
            $reaction->notifications(),
            'whether the customer needs another way to pay is yours to say',
        );
    }

    #[Test]
    public function theReinstatedDeadlineIsANewIdentityNotTheCancelledOne(): void
    {
        $process = self::collecting();
        $original = $process->state()->deadline->expect('placement always arms a deadline');
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed');

        $reinstated = $process->state()->deadline->expect('resuming always reinstates a deadline');

        self::assertFalse($reinstated->equals($original));
    }

    #[Test]
    public function aResumeRecordedOnAnotherOrderIsIgnored(): void
    {
        $process = self::suspended();

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', stream: 'order-9');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->suspended);
    }

    #[Test]
    public function aRedeliveredResumeDoesNotArmASecondDeadline(): void
    {
        $process = self::suspended();
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 9);
        $reinstated = $process->state()->deadline->unwrapOr(null)?->value;

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', version: 9);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($reinstated, $process->state()->deadline->unwrapOr(null)?->value);
    }

    // ---------------------------------------------------------- Funding tail --

    #[Test]
    public function anAdvanceWaitsForAllocationRatherThanCompletingTheProcess(): void
    {
        $process = self::suspended();

        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::assertSame(SettlementPhase::AwaitingAllocation, $process->state()->phase);
        self::assertTrue($process->state()->suspended, 'the advance resumes nothing');
        self::assertFalse($process->isComplete());
        self::assertSame([], $process->reaction()->commands());
        self::assertSame([], $process->reaction()->deadlines());
    }

    #[Test]
    public function aResumeAfterAnAdvanceLandedOnASuspendedOrderReArmsTheDeadline(): void
    {
        // The advance may cover only part of the order, so what it leaves is collected again
        // under a fresh deadline once you resume.
        $process = self::suspended();
        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed');

        self::assertSame(SettlementPhase::AwaitingAllocation, $process->state()->phase);
        self::assertFalse($process->state()->suspended);
        self::assertTrue($process->state()->deadline->isSome());
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(ScheduleDeadline::class, $process->reaction()->deadlines()[0]);
    }

    #[Test]
    public function aSuspensionAfterAnAdvanceLandedStandsTheArmedDeadlineDown(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        self::assertSame(SettlementPhase::AwaitingAllocation, $process->state()->phase);
        self::assertTrue($process->state()->suspended);
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $process->reaction()->deadlines()[0]);
        self::assertTrue($process->reaction()->deadlines()[0]->id()->equals($deadline));
    }

    #[Test]
    public function anAdvanceForOtherOrdersIsNotThisOrders(): void
    {
        $process = self::suspended();

        self::fromAdvance($process, self::funding(['order-2', 'order-3']), 'evt-funded');

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
    }

    #[Test]
    public function anAdvanceBeforeThePlacementIsIgnored(): void
    {
        $process = self::process();

        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function fundingLeavesAnArmedDeadlineArmedUntilTheOrderIsActuallyPaid(): void
    {
        // Disarming on the funding event would leave an order with nothing watching it if
        // the allocation never landed.
        $process = self::collecting();
        $deadline = $process->state()->deadline->unwrapOr(null)?->value;

        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::assertSame([], $process->reaction()->deadlines());
        self::assertSame($deadline, $process->state()->deadline->unwrapOr(null)?->value);
    }

    #[Test]
    public function theOrderBeingMarkedPaidStandsTheDeadlineDownAndKeepsTheProcessOpen(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        self::fromAdvance($process, self::funding(), 'evt-funded');

        self::markPaid($process);

        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
        self::assertTrue($process->state()->isCollectionOver());
        self::assertFalse($process->state()->isSettled(), 'a paid order can still fall back');
        self::assertFalse($process->isComplete());
        self::assertSame([], $process->reaction()->commands());
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $process->reaction()->deadlines()[0]);
        self::assertTrue($process->reaction()->deadlines()[0]->id()->equals($deadline));
        self::assertTrue($process->state()->deadline->isNone());
    }

    #[Test]
    public function anOrderPaidByOrdinaryMeansAlsoMovesTheProcessToPaid(): void
    {
        $process = self::collecting();

        self::markPaid($process);

        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function anotherOrderBeingPaidDoesNotCompleteThisProcess(): void
    {
        $process = self::collecting();

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderMarkedPaid(Money::of('120.00', 'GBP')),
            'evt-paid',
            OrderId::fromString('order-9'),
            self::ORDER,
        ));

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function anOrderRepaidAfterAFallBackStaysPaid(): void
    {
        // The consumer marks the order paid again once a re-payment fills the hole, and a
        // redelivery of the first `billing.order.marked_paid` reads the same.
        $process = self::collecting();
        self::markPaid($process);

        self::markPaid($process, 'evt-paid-again');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
    }

    #[Test]
    public function paidKeepsWhatIsInFlightAndDropsOnlyTheDeadlineAndAnOwedDraw(): void
    {
        $state = OrderSettlementState::fresh()
            ->started(self::order(), Money::of(self::DUE, 'GBP'), DeadlineId::fromString('deadline-1'))
            ->owingDraw()
            ->offering(self::balance(), Money::of('40.00', 'GBP'))
            ->awaitingPlacement(
                new PendingFunding(CapturedPaymentSource::of(self::payment()), Money::of('80.00', 'GBP')),
            );

        $paid = $state->paid();

        self::assertSame(SettlementPhase::Paid, $paid->phase);
        self::assertTrue($paid->isCollectionOver());
        self::assertFalse($paid->isSettled());
        self::assertTrue($paid->deadline->isNone());
        self::assertFalse($paid->drawOwed);
        self::assertTrue($paid->offered->isSome());
        self::assertCount(1, $paid->awaiting);
        self::assertFalse($state->isCollectionOver());
        self::assertSame(SettlementPhase::Complete, $paid->completed()->phase);
    }

    #[Test]
    public function expiringEndsCollectionWithoutSettlingAndKeepsWhatIsInFlight(): void
    {
        $state = OrderSettlementState::fresh()
            ->started(self::order(), Money::of(self::DUE, 'GBP'), DeadlineId::fromString('deadline-1'))
            ->owingDraw()
            ->offering(self::balance(), Money::of('40.00', 'GBP'))
            ->awaitingPlacement(
                new PendingFunding(CapturedPaymentSource::of(self::payment()), Money::of('80.00', 'GBP')),
            );

        $expiring = $state->expiring();

        self::assertSame(SettlementPhase::Expiring, $expiring->phase);
        self::assertTrue($expiring->isCollectionOver());
        self::assertFalse($expiring->isSettled());
        self::assertTrue($expiring->deadline->isNone());
        self::assertFalse($expiring->drawOwed);
        self::assertTrue($expiring->offered->isSome());
        self::assertCount(1, $expiring->awaiting);
        self::assertTrue($expiring->amountDue->isSome());
        self::assertSame(SettlementPhase::Paid, $expiring->paid()->phase);
    }

    /**
     * @return iterable<non-empty-string, array{SettlementPhase, bool}>
     */
    public static function phasesAndWhetherCollectionIsOver(): iterable
    {
        yield 'collecting' => [SettlementPhase::Collecting, false];
        yield 'awaiting allocation' => [SettlementPhase::AwaitingAllocation, false];
        yield 'expiring' => [SettlementPhase::Expiring, true];
        yield 'paid' => [SettlementPhase::Paid, true];
        yield 'complete' => [SettlementPhase::Complete, true];
    }

    #[Test]
    #[DataProvider('phasesAndWhetherCollectionIsOver')]
    public function collectionIsOverOnceTheOrderIsPaidOrFinal(SettlementPhase $phase, bool $over): void
    {
        $fresh = OrderSettlementState::fresh();
        $state = new OrderSettlementState(
            $phase,
            $fresh->order,
            $fresh->amountDue,
            $fresh->deadline,
            $fresh->balance,
            $fresh->offered,
            $fresh->applications,
            $fresh->funders,
            $fresh->collectedBy,
            $fresh->awaiting,
            $fresh->terminated,
            $fresh->allocation,
            $fresh->movements,
            $fresh->drawOwed,
        );

        self::assertSame($over, $state->isCollectionOver());
    }

    #[Test]
    public function aCaptureAfterTheOrderFellBackIsAllocatedToTheReopenedObligation(): void
    {
        // A chargeback or a clawback reversed funding after the order was paid. The customer
        // pays what is left by card, and that capture is offered to the order's stream, where
        // Allocation applies what the order owes.
        $repayment = PaymentId::fromString('pay-2');
        $process = self::collecting();
        self::markPaid($process);
        self::initiated($process, payment: $repayment, eventId: 'evt-initiated-2');

        self::captured($process, self::DUE, payment: $repayment, eventId: 'evt-captured-2');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(CapturedPaymentSource::of($repayment)));
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of(self::DUE, 'GBP')));

        self::recorded($process, CapturedPaymentSource::of($repayment), self::DUE);

        self::assertFalse($process->state()->hasUnaccountedMovement());
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aCaptureOnAnOrderStillPaidIsOfferedWholeAndAccountedAsSpill(): void
    {
        // Nothing was reversed, so the order owes nothing. The capture is offered whole, and
        // Allocation reports all of it as an overpayment rather than the money reaching nothing.
        $process = self::charging();
        self::markPaid($process);

        self::captured($process, '30.00', facts: self::obligation('0.00'));

        $command = $process->reaction()->commands()[0]->command ?? null;

        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertTrue($command->offered->isEqualTo(Money::of('30.00', 'GBP')));

        self::spilled($process, CapturedPaymentSource::of(self::payment()), '30.00');

        self::assertFalse($process->state()->isHoldingFunding());
        self::assertFalse($process->isComplete(), 'the order is paid, not final');

        self::finalised($process);

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aPaymentFollowedWhilePaidArmsNoDeadlineAndDrawsNoBalance(): void
    {
        // Collection is over: a reversal is not the customer failing to pay, and spending their
        // stored credit on it is a decision for the consumer, not a default.
        $process = self::process();
        self::placedWith($process, null);
        self::markPaid($process);

        self::initiated($process, facts: self::credit('40.00'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->drawOwed);

        self::captured($process, '80.00', facts: self::credit('40.00'));

        self::assertSame([], $process->reaction()->deadlines());

        foreach ($process->reaction()->commands() as $addressed) {
            self::assertNotInstanceOf(ApplyBalanceToOrder::class, $addressed->command);
            self::assertNotInstanceOf(SetPaymentDeadline::class, $addressed->command);
        }
    }

    #[Test]
    public function aLateDeadlineAfterPaymentExpiresNothing(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        self::markPaid($process);

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
    }

    #[Test]
    #[DataProvider('finalOrderEvents')]
    public function eachFinalOrderEventClosesAPaidProcess(object $payload): void
    {
        $process = self::collecting();
        self::markPaid($process);

        self::finalised($process, $payload);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Complete, $process->state()->phase);
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aFinalOrderEventWhileACaptureIsUnacknowledgedKeepsTheProcessOpen(): void
    {
        $process = self::charging();
        self::markPaid($process);
        self::captured($process, '80.00');

        self::finalised($process);

        self::assertSame(SettlementPhase::Complete, $process->state()->phase);
        self::assertFalse($process->isComplete());

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aFinalOrderEventThatOutranMarkedPaidStandsTheDeadlineDown(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');

        self::finalised($process);

        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(CancelDeadline::class, $process->reaction()->deadlines()[0]);
        self::assertTrue($process->reaction()->deadlines()[0]->id()->equals($deadline));
        self::assertSame([], $process->reaction()->commands());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function cancellingAnOrderStillBeingCollectedStandsTheDeadlineDownAndCompletes(): void
    {
        // Left armed, the deadline would fire and command an expiry of a cancelled order.
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');

        self::finalised($process, new OrderCancelled());

        self::assertCount(1, $process->reaction()->deadlines());
        self::assertTrue($process->reaction()->deadlines()[0]->id()->equals($deadline));
        self::assertSame([], $process->reaction()->commands());
        self::assertTrue($process->isComplete());
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function endingOrderEvents(): iterable
    {
        yield 'expired' => [new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS))];
        yield 'cancelled' => [new OrderCancelled()];
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function nonEndingFinalOrderEvents(): iterable
    {
        yield 'completed' => [new OrderCompleted()];
        yield 'refunded' => [new OrderMarkedRefunded(Money::of(self::DUE, 'GBP'))];
        yield 'partially refunded' => [new OrderMarkedPartiallyRefunded(Money::of('20.00', 'GBP'))];
    }

    /** A process that has offered a capture to `alloc-order-1` and is still waiting on it. */
    private static function offering(): OrderSettlementProcess
    {
        $process = self::charging();
        self::captured($process, '80.00');

        return $process;
    }

    /**
     * @return list<object>
     */
    private static function commandsOf(OrderSettlementProcess $process): array
    {
        return Vec\map($process->reaction()->commands(), static fn(AddressedCommand $c): object => $c->command);
    }

    #[Test]
    #[DataProvider('endingOrderEvents')]
    public function anEndedOrderClosesTheAllocationItWasOffered(object $payload): void
    {
        $process = self::offering();

        self::finalised($process, $payload);

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertEquals(new CloseAllocation(AllocationId::fromString('alloc-order-1')), $commands[0]->command);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(SettlementPhase::Complete, $process->state()->phase);
    }

    #[Test]
    #[DataProvider('endingOrderEvents')]
    public function anOrderEndedBeforeAnyOfferAsksWhichStreamToClose(object $payload): void
    {
        $process = self::collecting();
        $message = Delivery::of(self::TYPE, $payload, 'evt-final', self::order(), self::ORDER)->message;

        $request = $process->requires($message)->expect('an ending asks which stream to close');
        self::assertSame(FactKind::Outstanding, $request->kind);

        self::finalised($process, $payload, facts: self::obligation());

        self::assertEquals(
            [new CloseAllocation(AllocationId::fromString('alloc-order-1'))],
            self::commandsOf($process),
        );
    }

    #[Test]
    public function anOrderCancelledWhileItsDrawIsOwedAsksForTheStreamNotTheBalance(): void
    {
        $process = self::process();
        self::placedWith($process, null);
        self::assertTrue($process->state()->drawOwed);

        $request = $process
            ->requires(Delivery::of(self::TYPE, new OrderCancelled(), 'evt-final', self::order(), self::ORDER)->message)
            ->expect('an ending asks which stream to close');

        self::assertSame(FactKind::Outstanding, $request->kind);
    }

    #[Test]
    public function anEndingAsksNothingOnceTheStreamIsKnown(): void
    {
        $process = self::offering();
        self::recorded($process, CapturedPaymentSource::of(self::payment()), '80.00');

        self::assertTrue(
            $process
                ->requires(Delivery::of(self::TYPE, new OrderCancelled(), 'evt-f', self::order(), self::ORDER)->message)
                ->isNone(),
        );
    }

    #[Test]
    public function anotherOrdersEndingAsksNothing(): void
    {
        self::assertTrue(
            self::collecting()
                ->requires(Delivery::of(
                    self::TYPE,
                    new OrderCancelled(),
                    'evt-f',
                    OrderId::fromString('order-2'),
                    self::ORDER,
                )->message)
                ->isNone(),
        );
    }

    #[Test]
    public function anEndingTheReadSideCannotPlaceClosesNothingButStillCompletes(): void
    {
        $process = self::collecting();

        self::finalised($process, new OrderCancelled());

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function fundingHeldWhenTheOrderIsCancelledIsOfferedAfterTheClose(): void
    {
        // Captured before the read side could name the stream, so the money is still held.
        $process = self::charging();
        self::captured($process, '80.00', facts: ProcessFacts::none());
        self::assertNotSame([], $process->state()->awaiting);

        self::finalised($process, new OrderCancelled(), facts: self::obligation());

        $commands = self::commandsOf($process);
        self::assertCount(2, $commands);
        self::assertInstanceOf(CloseAllocation::class, $commands[0]);
        self::assertInstanceOf(AllocateFunding::class, $commands[1]);
    }

    #[Test]
    public function theStreamAlreadyOfferedToIsTheOneClosedWhateverTheReadSideSays(): void
    {
        // The first capture was offered to alloc-order-1; a second is still held, so the ending
        // asks the read side, which here names a different stream.
        $process = self::offering();
        self::captured($process, '20.00', 'gw-capture-2', eventId: 'evt-captured-2', facts: ProcessFacts::none());

        self::finalised(
            $process,
            new OrderCancelled(),
            facts: ProcessFacts::forRequest(
                FactRequest::outstanding(self::order()),
                new ObligationTarget(
                    AllocationId::fromString('alloc-elsewhere'),
                    self::order(),
                    Money::of(self::DUE, 'GBP'),
                ),
            ),
        );

        self::assertEquals(
            new CloseAllocation(AllocationId::fromString('alloc-order-1')),
            self::commandsOf($process)[0],
        );
    }

    #[Test]
    public function aRedeliveredCancellationClosesNothingAgain(): void
    {
        $process = self::offering();
        self::finalised($process, new OrderCancelled());
        self::assertFalse($process->isComplete(), 'the capture has not been acknowledged');

        self::finalised($process, new OrderCancelled(), eventId: 'evt-final-again');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    #[DataProvider('nonEndingFinalOrderEvents')]
    public function aCompletedOrRefundedOrderLeavesItsAllocationOpen(object $payload): void
    {
        $process = self::offering();

        self::finalised($process, $payload, facts: self::obligation());

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(
            $process
                ->requires(Delivery::of(self::TYPE, $payload, 'evt-f2', self::order(), self::ORDER)->message)
                ->isNone(),
        );
    }

    #[Test]
    public function anEndingBeforePlacementClosesNothing(): void
    {
        $process = self::process();

        self::finalised($process, new OrderCancelled(), facts: self::obligation());

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    #[DataProvider('finalOrderEvents')]
    public function aPaymentOpenedAfterTheOrderBecameFinalIsNotFollowed(object $payload): void
    {
        // A fallen-back order you expire or cancel can never be paid again, so a stale payment
        // link that names it must not be allocated against its obligation.
        $process = self::collecting();
        self::markPaid($process);
        self::finalised($process, $payload);

        self::initiated($process);
        self::captured($process, '80.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->funders);
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function theExpiryThisProcessCommandedClosesItWhenItArrives(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::finalised($process, new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aFinalOrderEventForAnotherOrderIsIgnored(): void
    {
        $process = self::collecting();
        self::markPaid($process);

        self::finalised($process, stream: OrderId::fromString('order-9'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
    }

    #[Test]
    public function aFinalOrderEventBeforePlacementIsIgnored(): void
    {
        $process = self::process();

        self::finalised($process);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aRedeliveredFinalOrderEventChangesNothing(): void
    {
        $process = self::collecting();
        self::closed($process);

        self::finalised($process, eventId: 'evt-final-again');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function anOrderPaidBeforeItWasPlacedIsIgnored(): void
    {
        $process = self::process();

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderMarkedPaid(Money::of('120.00', 'GBP')),
            'evt-paid',
            self::order(),
            self::ORDER,
        ));

        self::assertFalse($process->isComplete());
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aPaidProcessIgnoresSuspensionsAndAdvances(): void
    {
        // Money taken back after payment is the return saga's to unwind, and nothing you suspend,
        // resume or a lender advances reopens collection once the order has been paid.
        $process = self::suspended();
        self::fromAdvance($process, self::funding(), 'evt-funded');
        self::markPaid($process);

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended-late');
        self::assertTrue($process->reaction()->isEmpty());
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed-late');
        self::assertTrue($process->reaction()->isEmpty());
        self::fromAdvance($process, self::funding(), 'evt-funded-again');
        self::assertTrue($process->reaction()->isEmpty());

        self::assertSame(SettlementPhase::Paid, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aClosedProcessReactsToNothingFurther(): void
    {
        $process = self::collecting();
        self::closed($process);

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed-late');
        self::assertTrue($process->reaction()->isEmpty());
        self::fromAdvance($process, self::funding(), 'evt-funded-late');
        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());

        // Nothing reopens a final order, not even its own `billing.order.marked_paid` delivered late.
        self::markPaid($process, 'evt-paid-late');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Complete, $process->state()->phase);
    }

    // ------------------------------------------------- After the order is paid --

    #[Test]
    public function aWonDisputeRestoringTheCaptureIsNotCountedAgainstTheOriginalOffer(): void
    {
        // A chargeback reversed the capture after the order was paid, and the dispute was then
        // won: the chargeback process allocates the money back under the same funding source.
        // That allocation is not an answer to this process's offer, which was explained in full
        // long before, so it must neither be counted nor hold the process open.
        $process = self::charging();
        self::captured($process, self::DUE);
        self::recorded($process, CapturedPaymentSource::of(self::payment()), self::DUE);
        self::markPaid($process);

        self::recorded($process, CapturedPaymentSource::of(self::payment()), self::DUE, 'evt-restored');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->hasUnaccountedMovement());
        self::assertTrue($process->state()->funded(Money::zero('GBP'))->isEqualTo(Money::of(self::DUE, 'GBP')));

        self::finalised($process);

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aWonDisputeSpillingAfterARepaymentIsNotCountedAgainstTheOriginalOffer(): void
    {
        // The customer re-paid while the dispute was open, so the restored money finds the order
        // full and spills. The spill names the original capture's source all the same.
        $process = self::charging();
        self::captured($process, self::DUE);
        self::recorded($process, CapturedPaymentSource::of(self::payment()), self::DUE);
        self::markPaid($process);

        self::spilled($process, CapturedPaymentSource::of(self::payment()), self::DUE, 'evt-restored-spill');

        self::assertFalse($process->state()->hasUnaccountedMovement());

        self::finalised($process);

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function anOfferStillWaitingOnItsStreamIsAnsweredInPartsUntilExplained(): void
    {
        // Only a movement already explained in full stops listening. One still waiting takes
        // every fact for its source, in as many parts as the stream answers in.
        $process = self::charging();
        self::captured($process, self::DUE);
        self::markPaid($process);

        self::recorded($process, CapturedPaymentSource::of(self::payment()), '100.00');

        self::assertTrue($process->state()->hasUnaccountedMovement());

        self::spilled($process, CapturedPaymentSource::of(self::payment()), '20.00');

        self::assertFalse($process->state()->hasUnaccountedMovement());
    }

    #[Test]
    #[DataProvider('finalOrderEvents')]
    public function aDeclineAfterTheOrderBecameFinalRaisesNoFallback(object $payload): void
    {
        // A payment the process was already following is still pending when the order becomes
        // final. Its decline stops it being waited on, but a final order needs no other way to
        // pay, whether it was paid first or not.
        $process = self::charging();
        self::finalised($process, $payload);

        self::failed($process);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->hasPendingFunder());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aDeclineOfARepaymentAfterThePaidOrderWasCompletedRaisesNoFallback(): void
    {
        $repayment = PaymentId::fromString('pay-2');
        $process = self::collecting();
        self::markPaid($process);
        self::initiated($process, payment: $repayment, eventId: 'evt-initiated-2');
        self::finalised($process);

        self::assertFalse($process->isComplete(), 'the re-payment has not answered');

        self::failed($process, $repayment, 'evt-failed-2');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function creditAppliedByHandAfterThePaidOrderWasCompletedIsNotAllocated(): void
    {
        // A re-payment still pending keeps the process open after the order is completed. The
        // consumer's own application, delivered late, is the consumer's to allocate.
        $repayment = PaymentId::fromString('pay-2');
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');
        self::recorded($process, self::balanceSource(), '40.00');
        self::markPaid($process);
        self::initiated($process, payment: $repayment, eventId: 'evt-initiated-2');
        self::finalised($process);

        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
        self::assertFalse($process->state()->hasApplied(EventId::fromString('evt-applied-by-hand')));
        self::assertFalse($process->state()->hasUnaccountedMovement());
    }

    #[Test]
    public function creditAppliedByHandAfterAnExpiryIsNotAllocated(): void
    {
        // Collection ended without the order being paid. The application is still not this
        // process's own draw, so it is not this process's to allocate.
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');
        self::recorded($process, self::balanceSource(), '40.00');
        self::initiated($process);
        self::finalised($process, new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)));

        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function theAnswerToTheOwnDrawStillReachesAFinalOrder(): void
    {
        $process = self::drawing('40.00');
        self::closed($process);

        self::applied($process, '40.00', 'evt-applied');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertSame([], $process->reaction()->notifications());
    }

    // ------------------------------------------------------------- Deadlines --

    #[Test]
    public function aFiringOfTheHeldDeadlineExpiresTheOrder(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        $firedAt = Instant::of(self::PLACED_AT + self::WINDOW_SECONDS);

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, $firedAt),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame(self::ORDER, $commands[0]->target->toString());
        self::assertInstanceOf(ExpireOrder::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->expiredAt->isEqualTo($firedAt));
        self::assertSame([], $process->reaction()->deadlines());
    }

    #[Test]
    public function aFiringLeavesTheProcessOpenUntilTheOrderHasActuallyExpired(): void
    {
        // The order may refuse the expiry: it can have been paid in the same breath, with
        // `billing.order.marked_paid` still on its way. Only `billing.order.expired` proves the order is final.
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::assertSame(SettlementPhase::Expiring, $process->state()->phase);
        self::assertTrue($process->state()->deadline->isNone());
        self::assertFalse($process->isComplete());

        self::finalised($process, new OrderExpired(Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)));

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aRepaymentAfterAFallBackIsAllocatedWhenTheDeadlineFiredAsTheOrderWasPaid(): void
    {
        // The deadline fires after the order was paid but before `billing.order.marked_paid` reaches
        // the process. The order refuses the expiry, the paid event lands, and the order later
        // falls back: the customer's next payment must still reach it.
        $process = self::charging();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        self::captured($process, self::DUE);
        self::recorded($process, CapturedPaymentSource::of(self::payment()), self::DUE);

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));
        self::markPaid($process);

        self::assertSame(SettlementPhase::Paid, $process->state()->phase);

        $repayment = PaymentId::fromString('pay-2');
        self::initiated($process, payment: $repayment, eventId: 'evt-initiated-2');
        self::captured($process, self::DUE, payment: $repayment, eventId: 'evt-captured-2');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(CapturedPaymentSource::of($repayment)));
    }

    /** The deadline this process holds fires, and it commands the order to expire. */
    private static function deadlineFired(OrderSettlementProcess $process): void
    {
        $deadline = $process->state()->deadline->expect('a collecting process holds a deadline');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));
    }

    #[Test]
    public function aDeclineWhileTheOrderIsExpiringRaisesNoFallback(): void
    {
        // The customer was paying at the last moment and the card was declined after the
        // deadline fired. The order has been told to expire, so nobody is asked to pay it.
        $process = self::charging();
        self::deadlineFired($process);

        self::failed($process);

        self::assertSame([], $process->reaction()->notifications());
        self::assertTrue($process->state()->hasTerminated(self::payment()));
    }

    #[Test]
    public function creditAppliedByHandWhileTheOrderIsExpiringIsNotAllocated(): void
    {
        $process = self::drawing('40.00');
        self::applied($process, '40.00', 'evt-applied');
        self::recorded($process, self::balanceSource(), '40.00');
        self::deadlineFired($process);

        self::applied($process, '10.00', 'evt-applied-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->awaiting);
    }

    #[Test]
    public function theAnswerToTheOwnDrawStillReachesAnExpiringOrder(): void
    {
        $process = self::drawing('40.00');
        self::deadlineFired($process);

        self::applied($process, '40.00', 'evt-applied');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(self::balanceSource()));
    }

    #[Test]
    public function aSuspensionReachingAnExpiringProcessPutsItBackToCollectingHeld(): void
    {
        // The order recorded the suspension while it was live, and it refuses to expire while
        // suspended, so the expiry commanded when the old deadline fired was refused. The order is
        // still owed, held until you resume it.
        $process = self::collecting();
        self::deadlineFired($process);

        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        self::assertSame([], $process->reaction()->commands());
        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertTrue($process->state()->suspended);
        self::assertTrue($process->state()->deadline->isNone());

        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed');

        self::assertCount(1, $process->reaction()->deadlines());
        self::assertInstanceOf(ScheduleDeadline::class, $process->reaction()->deadlines()[0]);
    }

    #[Test]
    public function aCaptureWhileTheOrderIsExpiringIsStillAllocated(): void
    {
        // Money that arrives after the deadline fired has still left the customer, so it is
        // offered to the order; if the order expired, Allocation spills it as an overpayment.
        $process = self::charging();
        self::deadlineFired($process);

        self::captured($process, self::DUE);

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertFalse($process->state()->isSettled());
    }

    #[Test]
    public function aFiringOfASupersededDeadlineExpiresNothing(): void
    {
        // The defect this pins. Cancellation races with firing and may be best-effort at
        // the port, so a deadline the process no longer holds must expire nothing —
        // otherwise a resumed order dies on its pre-suspension timer.
        $process = self::collecting();
        $original = $process->state()->deadline->expect('placement always arms a deadline');
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($original, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aDuplicateFiringExpiresTheOrderOnlyOnce(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        $fired = new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS));
        $process->handle(Delivery::of(self::TYPE, $fired, 'evt-fired', self::order(), self::ORDER));

        $process->handle(Delivery::of(self::TYPE, $fired, 'evt-fired-again', self::order(), self::ORDER));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aFiringWhileSuspendedExpiresNothingBecauseNoDeadlineIsHeld(): void
    {
        $process = self::collecting();
        $deadline = $process->state()->deadline->expect('placement always arms a deadline');
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + self::WINDOW_SECONDS)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->suspended);
    }

    // ---------------------------------------------------------------- Misc --

    #[Test]
    public function anUnsubscribedMessageIsIgnored(): void
    {
        $process = self::collecting();

        $process->handle(Delivery::of(self::TYPE, new stdClass(), 'evt-other', self::order(), self::ORDER));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
    }

    #[Test]
    public function aProcessThatHasHandledNothingHasDecidedNothingToRead(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This process has not handled a message yet, so it has decided nothing.');

        self::process()->reaction();
    }

    #[Test]
    public function aProcessResumedFromPersistedStateCarriesOnWhereItLeftOff(): void
    {
        // A runner rebuilds the saga from its store for every message. Starting it from
        // nothing would forget the payment this order follows — and the capture that then
        // arrives would be ignored as belonging to nobody.
        $persisted = self::charging()->state();
        $resumed = new OrderSettlementProcess(Duration::ofSeconds(self::WINDOW_SECONDS), $persisted);

        self::captured($resumed, '80.00');

        $commands = $resumed->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('80.00', 'GBP')));
    }

    #[Test]
    public function aFreshProcessKnowsNothingAndHasDecidedNothing(): void
    {
        $process = self::process();

        self::assertSame(SettlementPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->state()->isStarted());
        self::assertTrue($process->state()->amountDue->isNone());
        self::assertTrue($process->state()->deadline->isNone());
        self::assertFalse($process->isComplete());
    }
}
