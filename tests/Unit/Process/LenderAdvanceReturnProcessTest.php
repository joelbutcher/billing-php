<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Financing\Event\AdvanceReturn;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;
use stdClass;

#[CoversClass(LenderAdvanceReturnProcess::class)]
#[CoversClass(LenderAdvanceState::class)]
#[CoversClass(LenderAdvanceReturnState::class)]
#[CoversClass(LenderAdvanceReturned::class)]
#[CoversClass(LenderAdvanceEndingReturned::class)]
final class LenderAdvanceReturnProcessTest extends TestCase
{
    private const string TYPE = 'lender_advance_return';

    private const string CAUSATION = 'evt-clawback#lender-advance-return';

    private static function advance(): LenderAdvanceId
    {
        return LenderAdvanceId::fromString('advance-1');
    }

    private static function source(): FundingSourceRef
    {
        return FundingSourceRef::lenderAdvance('advance-1');
    }

    /**
     * @param list<non-empty-string> $orders
     *
     * @return Vector<OrderId>
     */
    private static function orders(array $orders): Vector
    {
        return new Vector(Vec\map($orders, OrderId::fromString(...)));
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function clawback(
        string $amount = '120.00',
        array $orders = ['order-1'],
    ): LenderAdvanceClawbackRecorded {
        return new LenderAdvanceClawbackRecorded(
            TransactionId::fromString('txn-clawback'),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'advance_clawback', 'cb_1'),
            self::orders($orders),
            Instant::of(1_700_000_000),
        );
    }

    private static function target(string $order, string $allocated): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($allocated, 'GBP'),
        );
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function allocated(array $orders, ObligationTarget ...$targets): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::allocatedBy('lender_advance:advance-1', ...Vec\map($orders, OrderId::fromString(...))),
            ...$targets,
        );
    }

    private static function returned(
        LenderAdvanceReturnProcess $process,
        ProcessFacts $facts,
        ?AdvanceReturn $return = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            $return ?? self::clawback(),
            'evt-clawback',
            self::advance(),
            'advance-1',
            $facts,
        ));
    }

    private static function reversal(
        string $order,
        string $amount,
        ?FundingSourceRef $source = null,
    ): AllocationReversed {
        return new AllocationReversed(
            $source ?? self::source(),
            Money::of($amount, 'GBP'),
            ObligationRef::forOrder(OrderId::fromString($order)),
        );
    }

    private static function acknowledge(
        LenderAdvanceReturnProcess $process,
        string $order,
        string $amount,
        ?string $causation = self::CAUSATION,
        string $eventId = 'evt-reversed',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal($order, $amount),
            "{$eventId}-{$order}",
            AllocationId::fromString("alloc-{$order}"),
            causation: $causation,
        ));
    }

    /**
     * @return list<LenderAdvanceReturned>
     */
    private static function announced(LenderAdvanceReturnProcess $process): array
    {
        $announced = [];

        foreach ($process->reaction()->notifications() as $notification) {
            if (!$notification instanceof LenderAdvanceReturned) {
                continue;
            }

            $announced[] = $notification;
        }

        return $announced;
    }

    /** True when every return planned so far has had all its reversals acknowledged. */
    private static function settled(LenderAdvanceReturnProcess $process): bool
    {
        return $process->state()->planned !== [] && $process->state()->returns === [];
    }

    #[Test]
    public function itIsStoredUnderItsStableProcessType(): void
    {
        self::assertSame('lender_advance_return', LenderAdvanceReturnProcess::type()->value);
    }

    #[Test]
    public function itSubscribesToEveryReturnAndTheReversalAcknowledgements(): void
    {
        self::assertSame(
            [
                LenderAdvanceClawbackRecorded::class => MessageHeaders::CORRELATION_ID,
                LenderAdvanceRefundedToLender::class => MessageHeaders::CORRELATION_ID,
                LenderAdvanceEndedEarly::class => MessageHeaders::CORRELATION_ID,
                AllocationReversed::class => MessageHeaders::CORRELATION_ID,
            ],
            LenderAdvanceReturnProcess::correlateBy(),
        );
    }

    #[Test]
    public function oneAdvanceIsOneProcessInstance(): void
    {
        $route = LenderAdvanceReturnProcess::route(new Message(self::clawback(), [
            Header::AGGREGATE_ROOT_ID => self::advance(),
        ]));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame(['advance-1'], $route->scopes);
        self::assertSame(
            ProcessRouteKind::None,
            LenderAdvanceReturnProcess::route(new Message(self::clawback()))->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            LenderAdvanceReturnProcess::route(new Message(self::reversal('order-1', '1.00')))->kind,
        );
        self::assertSame(ProcessRouteKind::None, LenderAdvanceReturnProcess::route(new Message(new stdClass()))->kind);
    }

    #[Test]
    public function itAsksWhatThisAdvanceAllocatedToEachOfItsOrders(): void
    {
        $request = new LenderAdvanceReturnProcess()
            ->requires(new Message(self::clawback('120.00', ['order-2', 'order-1']), [
                Header::AGGREGATE_ROOT_ID => self::advance(),
            ]))
            ->unwrapOr(null);

        self::assertInstanceOf(FactRequest::class, $request);
        self::assertSame(FactKind::AllocatedBySource, $request->kind);
        self::assertSame('lender_advance:advance-1', $request->fundingSource->unwrapOr(null));
        self::assertSame(
            ['order-2', 'order-1'],
            Vec\map($request->orders, static fn(OrderId $order): string => $order->value),
        );
    }

    #[Test]
    public function nothingIsAskedOfAReturnOnNoAdvanceOrOfAnythingElse(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::assertTrue($process->requires(new Message(self::clawback()))->isNone());
        self::assertTrue($process->requires(new Message(self::reversal('order-1', '1.00'), [
            Header::AGGREGATE_ROOT_ID => self::advance(),
        ]))->isNone());
    }

    /**
     * @return iterable<string, array{AdvanceReturn}>
     */
    public static function everyKindOfReturn(): iterable
    {
        yield 'advance_clawback' => [self::clawback()];
        yield 'refund to the lender' => [new LenderAdvanceRefundedToLender(
            TransactionId::fromString('txn-clawback'),
            Money::of('120.00', 'GBP'),
            [new TaxTotal('LEVY', Money::of('20.00', 'GBP'))],
            new ExternalRef(Provider::fromString('acme_lender'), 'refund', 'rf_1'),
            self::orders(['order-1']),
            Instant::of(1_700_000_000),
        )];
        yield 'early ending' => [self::endedEarly('120.00', '70.00')];
    }

    private static function endedEarly(string $taken, string $undone): LenderAdvanceEndedEarly
    {
        return new LenderAdvanceEndedEarly(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            Money::of($taken, 'GBP'),
            Money::of($undone, 'GBP'),
            [],
            new ExternalRef(Provider::fromString('acme_lender'), 'early_ending', 'END-1'),
            EndingReason::cancelled(),
            self::orders(['order-1']),
            Instant::of(1_700_000_000),
        );
    }

    /**
     * @return list<LenderAdvanceEndingReturned>
     */
    private static function endingsAnnounced(LenderAdvanceReturnProcess $process): array
    {
        $announced = [];

        foreach ($process->reaction()->notifications() as $notification) {
            if (!$notification instanceof LenderAdvanceEndingReturned) {
                continue;
            }

            $announced[] = $notification;
        }

        return $announced;
    }

    #[Test]
    public function anEarlyEndingIsReversedAndReportedWithBothAmounts(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned(
            $process,
            self::allocated(['order-1'], self::target('order-1', '900.00')),
            self::endedEarly('500.00', '300.00'),
        );

        // Remembered while the reversal is in flight, so a stored state still knows the split.
        $inFlight = $process->state()->returns[0];
        self::assertTrue($inFlight->undone->unwrapOr(null)?->isEqualTo(Money::of('300.00', 'GBP')));
        self::assertTrue($inFlight->reason->unwrapOr(null)?->equals(EndingReason::cancelled()));
        self::assertSame([], self::endingsAnnounced($process));

        self::acknowledge($process, 'order-1', '500.00');

        $announced = self::endingsAnnounced($process);

        self::assertSame([], self::announced($process), 'an early ending is reported once, with its split');
        self::assertCount(1, $announced);
        self::assertTrue($announced[0]->advance->equals(self::advance()));
        self::assertSame('txn-end-rtl', $announced[0]->transaction->value);
        self::assertSame(
            ['order-1'],
            Vec\map($announced[0]->orders, static fn(OrderId $order): string => $order->value),
        );
        self::assertTrue($announced[0]->returned->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($announced[0]->undone->isEqualTo(Money::of('300.00', 'GBP')));
        self::assertTrue($announced[0]->owedAgain->isEqualTo(Money::of('200.00', 'GBP')));
        self::assertTrue($announced[0]->reversed->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($announced[0]->shortfall()->isZero());
        self::assertTrue($announced[0]->returnedAt->isEqualTo(Instant::of(1_700_000_000)));
        self::assertTrue($announced[0]->reason->equals(EndingReason::cancelled()));
    }

    #[Test]
    public function anEarlyEndingLargerThanWhatIsAllocatedReportsTheShortfall(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned(
            $process,
            self::allocated(['order-1'], self::target('order-1', '400.00')),
            self::endedEarly('500.00', '0.00'),
        );
        self::acknowledge($process, 'order-1', '400.00');

        $announced = self::endingsAnnounced($process);

        self::assertCount(1, $announced);
        self::assertTrue($announced[0]->undone->isZero());
        self::assertTrue($announced[0]->owedAgain->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($announced[0]->reversed->isEqualTo(Money::of('400.00', 'GBP')));
        self::assertTrue($announced[0]->shortfall()->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function aPlainClawbackStillReportsLenderAdvanceReturned(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        self::assertTrue($process->state()->returns[0]->undone->isNone());
        self::assertTrue($process->state()->returns[0]->reason->isNone());

        self::acknowledge($process, 'order-1', '120.00');

        self::assertCount(1, self::announced($process));
        self::assertSame([], self::endingsAnnounced($process));
    }

    #[Test]
    #[DataProvider('everyKindOfReturn')]
    public function aReturnReversesTheAdvancesAllocationDemandingItsOwnCausation(AdvanceReturn $return): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')), $return);

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(self::CAUSATION, $commands[0]->causation->unwrapOr(null));
        self::assertInstanceOf(ReverseAllocation::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(self::source()));
        self::assertTrue($commands[0]->command->amount->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue(
            $commands[0]->command->obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))),
        );
        self::assertSame([], self::announced($process));
        self::assertFalse(self::settled($process));
    }

    /**
     * @return iterable<string, array{AdvanceReturn, AdvanceReturnKind}>
     */
    public static function everyReturnWithItsKind(): iterable
    {
        $returns = \iterator_to_array(self::everyKindOfReturn());

        yield 'clawback' => [$returns['advance_clawback'][0], AdvanceReturnKind::Clawback];
        yield 'refund to the lender' => [$returns['refund to the lender'][0], AdvanceReturnKind::RefundToLender];
        yield 'early ending' => [$returns['early ending'][0], AdvanceReturnKind::EarlyEnding];
    }

    #[Test]
    #[DataProvider('everyReturnWithItsKind')]
    public function theReturnKeepsItsKindUntilItIsAnnounced(AdvanceReturn $return, AdvanceReturnKind $kind): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')), $return);

        // Remembered while the reversal is in flight, so a stored state still knows it.
        self::assertSame($kind, $process->state()->returns[0]->kind->unwrapOr(null));

        self::acknowledge($process, 'order-1', '120.00');

        // An early ending is announced by a notification of its own, which is its kind.
        $kinds = [
            ...Vec\map(self::announced($process), static fn(LenderAdvanceReturned $n): AdvanceReturnKind => $n->kind),
            ...Vec\map(
                self::endingsAnnounced($process),
                static fn(LenderAdvanceEndingReturned $n): AdvanceReturnKind => AdvanceReturnKind::EarlyEnding,
            ),
        ];

        self::assertSame([$kind], $kinds);
    }

    #[Test]
    public function theBusinessEventWaitsForTheReversalAndNamesWhatCameBack(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        self::acknowledge($process, 'order-1', '120.00');

        self::assertTrue(self::settled($process));

        $announced = self::announced($process);

        self::assertCount(1, $announced);
        self::assertTrue($announced[0]->advance->equals(self::advance()));
        self::assertSame('txn-clawback', $announced[0]->transaction->value);
        self::assertSame(
            ['order-1'],
            Vec\map($announced[0]->orders, static fn(OrderId $order): string => $order->value),
        );
        self::assertTrue($announced[0]->returned->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($announced[0]->reversed->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($announced[0]->shortfall()->isZero());
        self::assertTrue($announced[0]->returnedAt->isEqualTo(Instant::of(1_700_000_000)));
    }

    #[Test]
    public function aPartialReturnReversesOnlyWhatWentBackInTheAdvancesPriority(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::returned(
            $process,
            self::allocated(
                ['order-1', 'order-2'],
                self::target('order-1', '500.00'),
                self::target('order-2', '300.00'),
            ),
            self::clawback('600.00', ['order-1', 'order-2']),
        );

        $reversals = Vec\map($process->reaction()->commands(), static fn(AddressedCommand $command): array => [
            $command->target->toString(),
            $command->command instanceof ReverseAllocation ? $command->command->amount->getAmount()->__toString() : '',
        ]);

        self::assertSame(
            [
                ['alloc-order-1', '500.00'],
                ['alloc-order-2', '100.00'],
            ],
            $reversals,
        );

        self::acknowledge($process, 'order-1', '500.00');
        self::assertSame([], self::announced($process));

        self::acknowledge($process, 'order-2', '100.00');
        self::assertCount(1, self::announced($process));
    }

    #[Test]
    public function anOrderThisAdvanceNeverFundedIsNotWaitedOn(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::returned(
            $process,
            self::allocated(['order-1', 'order-2'], self::target('order-1', '0.00'), self::target('order-2', '120.00')),
            self::clawback('120.00', ['order-1', 'order-2']),
        );

        self::assertSame(['alloc-order-2'], Vec\keys($process->state()->returns[0]->awaiting));

        self::acknowledge($process, 'order-2', '120.00');

        self::assertSame(
            ['order-2'],
            Vec\map(self::announced($process)[0]->orders, static fn(OrderId $order): string => $order->value),
        );
    }

    #[Test]
    public function aReturnLargerThanWhatIsAllocatedReversesTheMostItCanAndReportsTheShortfall(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '80.00')));

        self::assertTrue(
            $process->reaction()->commands()[0]->command instanceof ReverseAllocation
            && $process->reaction()->commands()[0]->command->amount->isEqualTo(Money::of('80.00', 'GBP')),
        );

        self::acknowledge($process, 'order-1', '80.00');

        $announced = self::announced($process)[0];

        self::assertTrue($announced->reversed->isEqualTo(Money::of('80.00', 'GBP')));
        self::assertTrue($announced->shortfall()->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function aReturnWithNothingAllocatedIsAnnouncedAtOnceNamingNoOrder(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::returned($process, self::allocated(['order-1'], self::target('order-1', '0.00')));

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::settled($process));

        $announced = self::announced($process);

        self::assertCount(1, $announced);
        self::assertSame([], $announced[0]->orders);
        self::assertTrue($announced[0]->reversed->isZero());
        self::assertTrue($announced[0]->shortfall()->isEqualTo(Money::of('120.00', 'GBP')));
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function secondClawback(string $amount, array $orders): LenderAdvanceClawbackRecorded
    {
        return new LenderAdvanceClawbackRecorded(
            TransactionId::fromString('txn-clawback-2'),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'advance_clawback', 'cb_2'),
            self::orders($orders),
            Instant::of(1_700_000_100),
        );
    }

    /**
     * @return list<array{string, string}>
     */
    private static function reversals(LenderAdvanceReturnProcess $process): array
    {
        return Vec\map($process->reaction()->commands(), static fn(AddressedCommand $command): array => [
            $command->target->toString(),
            $command->command instanceof ReverseAllocation ? $command->command->amount->getAmount()->__toString() : '',
        ]);
    }

    #[Test]
    public function twoReturnsPlannedBeforeEitherReversalLandsNeverAskAStreamForMoreThanItHolds(): void
    {
        // An 800.00 advance allocated 500.00 to order A and 300.00 to order B. Two 400.00 returns
        // are planned before either reversal reaches the read side, so both see A at 500.00.
        // Planned on that alone, the second would ask A for 400.00 when only 100.00 is left, the
        // stream would refuse it, and the return would wait for ever without announcing.
        $process = new LenderAdvanceReturnProcess();
        $stale = self::allocated(
            ['order-1', 'order-2'],
            self::target('order-1', '500.00'),
            self::target('order-2', '300.00'),
        );

        self::returned($process, $stale, self::clawback('400.00', ['order-1', 'order-2']));

        self::assertSame([['alloc-order-1', '400.00']], self::reversals($process));

        $process->handle(Delivery::of(
            self::TYPE,
            self::secondClawback('400.00', ['order-1', 'order-2']),
            'evt-clawback-2',
            self::advance(),
            'advance-1',
            $stale,
        ));

        self::assertSame(
            [
                ['alloc-order-1', '100.00'],
                ['alloc-order-2', '300.00'],
            ],
            self::reversals($process),
        );

        $second = 'evt-clawback-2#lender-advance-return';

        foreach ($process->reaction()->commands() as $command) {
            self::assertSame($second, $command->causation->unwrapOr(null));
        }

        // Each return is acknowledged by its own reversals and announced on its own.
        self::acknowledge($process, 'order-1', '100.00', $second, 'evt-second');
        self::acknowledge($process, 'order-2', '300.00', $second, 'evt-second');

        $announced = self::announced($process);

        self::assertCount(1, $announced);
        self::assertSame('txn-clawback-2', $announced[0]->transaction->value);
        self::assertTrue($announced[0]->reversed->isEqualTo(Money::of('400.00', 'GBP')));
        self::assertFalse(self::settled($process), 'the first return is still waiting on its reversal');

        self::acknowledge($process, 'order-1', '400.00');

        self::assertSame('txn-clawback', self::announced($process)[0]->transaction->value);
        self::assertTrue(self::settled($process));
    }

    #[Test]
    public function aReadSideAlreadyShowingEarlierReversalsBoundsTheNextReturnOnItsOwn(): void
    {
        // Once the read side has caught up it is at or below what this saga remembers, so the
        // lower of the two is the read side's, and nothing is reversed twice.
        $process = new LenderAdvanceReturnProcess();
        self::returned(
            $process,
            self::allocated(['order-1'], self::target('order-1', '500.00')),
            self::clawback('100.00'),
        );

        $process->handle(Delivery::of(
            self::TYPE,
            self::secondClawback('400.00', ['order-1']),
            'evt-clawback-2',
            self::advance(),
            'advance-1',
            self::allocated(['order-1'], self::target('order-1', '350.00')),
        ));

        self::assertSame([['alloc-order-1', '350.00']], self::reversals($process));
    }

    #[Test]
    public function everyEarlierReturnIsRememberedNotJustTheLast(): void
    {
        // Three returns, each planned against a read side that shows none of them yet. The first
        // empties A, the second empties B; the third must still find A empty, and a redelivery of
        // the first, after the second, must still plan nothing.
        $process = new LenderAdvanceReturnProcess();
        $stale = self::allocated(
            ['order-1', 'order-2'],
            self::target('order-1', '500.00'),
            self::target('order-2', '300.00'),
        );

        self::returned($process, $stale, self::clawback('500.00', ['order-1', 'order-2']));

        $process->handle(Delivery::of(
            self::TYPE,
            self::secondClawback('300.00', ['order-1', 'order-2']),
            'evt-clawback-2',
            self::advance(),
            'advance-1',
            $stale,
        ));

        self::assertSame([['alloc-order-2', '300.00']], self::reversals($process));

        self::returned($process, $stale, self::clawback('500.00', ['order-1', 'order-2']));

        self::assertTrue($process->reaction()->isEmpty(), 'the first return has been planned already');

        $process->handle(Delivery::of(
            self::TYPE,
            new LenderAdvanceRefundedToLender(
                TransactionId::fromString('txn-refund'),
                Money::of('100.00', 'GBP'),
                [],
                new ExternalRef(Provider::fromString('acme_lender'), 'refund', 'rf_1'),
                self::orders(['order-1', 'order-2']),
                Instant::of(1_700_000_200),
            ),
            'evt-refund',
            self::advance(),
            'advance-1',
            $stale,
        ));

        self::assertSame([], self::reversals($process), 'nothing the advance allocated is left');
        self::assertTrue(self::announced($process)[0]->shortfall()->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function itNeverCompletesBecauseTheLenderCanTakeMoreBack(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));
        self::acknowledge($process, 'order-1', '120.00');

        self::assertTrue(self::settled($process));
        self::assertFalse($process->isComplete());
        self::assertFalse(new LenderAdvanceReturnProcess()->isComplete());
    }

    #[Test]
    public function aNonPositiveReturnDoesNotThrowInsideAConsumer(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::returned(
            $process,
            self::allocated(['order-1'], self::target('order-1', '120.00')),
            self::clawback('0.00'),
        );

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::settled($process));
    }

    #[Test]
    public function factsAnsweringADifferentQuestionReverseNothing(): void
    {
        // What an order still owes is not what this advance allocated to it; reversing against
        // it could take back a deposit the customer paid.
        $process = new LenderAdvanceReturnProcess();

        self::returned($process, ProcessFacts::forRequest(
            FactRequest::outstanding(OrderId::fromString('order-1')),
            self::target('order-1', '120.00'),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->planned);
    }

    #[Test]
    public function aReturnRecordedOnNoAdvanceReversesNothing(): void
    {
        $process = new LenderAdvanceReturnProcess();

        $process->handle(Delivery::of(
            self::TYPE,
            self::clawback(),
            'evt-clawback',
            OrderId::fromString('order-1'),
            facts: self::allocated(['order-1'], self::target('order-1', '120.00')),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->planned);
    }

    #[Test]
    #[DataProvider('everyKindOfReturn')]
    public function aRedeliveredReturnDoesNotReverseTwice(AdvanceReturn $return): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')), $return);
        $before = $process->state();

        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')), $return);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($before, $process->state());
    }

    #[Test]
    public function aRedeliveredEarlyEndingPlansNothingTwiceAndIsAnnouncedOnce(): void
    {
        $process = new LenderAdvanceReturnProcess();
        $ending = self::endedEarly('500.00', '300.00');
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '900.00')), $ending);
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '900.00')), $ending);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertCount(1, $process->state()->planned);

        self::acknowledge($process, 'order-1', '500.00');

        $announced = self::endingsAnnounced($process);
        self::assertCount(1, $announced);
        self::assertTrue($announced[0]->undone->isEqualTo(Money::of('300.00', 'GBP')));

        self::returned($process, self::allocated(['order-1'], self::target('order-1', '400.00')), $ending);
        self::assertTrue($process->reaction()->isEmpty());

        self::acknowledge($process, 'order-1', '500.00');
        self::assertSame([], self::endingsAnnounced($process));
        self::assertSame([], self::announced($process));
    }

    #[Test]
    public function aReversalAnotherReturnCausedAcknowledgesNothing(): void
    {
        // Two returns on one advance can reverse the same amount on the same stream: only the
        // causation tells this saga's reversal from the other's.
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        self::acknowledge($process, 'order-1', '120.00', 'evt-other#lender-advance-return');
        self::acknowledge($process, 'order-1', '120.00', null, 'evt-uncaused');

        self::assertFalse(self::settled($process));
        self::assertSame([], self::announced($process));
    }

    #[Test]
    public function aReversalForADifferentObligationOrAmountAcknowledgesNothing(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationReversed(
                self::source(),
                Money::of('120.00', 'GBP'),
                ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('line-1')),
            ),
            'evt-line',
            AllocationId::fromString('alloc-order-1'),
            causation: self::CAUSATION,
        ));
        self::acknowledge($process, 'order-1', '100.00');

        self::assertFalse(self::settled($process));
    }

    #[Test]
    public function aReversalFromAnotherSourceOrStreamAcknowledgesNothing(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal('order-1', '120.00', FundingSourceRef::capturedPayment('payment-1')),
            'evt-card',
            AllocationId::fromString('alloc-order-1'),
            causation: self::CAUSATION,
        ));
        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal('order-1', '120.00'),
            'evt-no-stream',
            self::advance(),
            causation: self::CAUSATION,
        ));
        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal('order-2', '120.00'),
            'evt-other-stream',
            AllocationId::fromString('alloc-order-2'),
            causation: self::CAUSATION,
        ));

        self::assertFalse(self::settled($process));
    }

    #[Test]
    public function aReversalBeforeAnyReturnIsIgnored(): void
    {
        $process = new LenderAdvanceReturnProcess();

        self::acknowledge($process, 'order-1', '120.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse(self::settled($process));
    }

    #[Test]
    public function aRedeliveredReversalIsNeitherCountedNorAnnouncedTwice(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned(
            $process,
            self::allocated(['order-1', 'order-2'], self::target('order-1', '60.00'), self::target('order-2', '60.00')),
            self::clawback('120.00', ['order-1', 'order-2']),
        );

        self::acknowledge($process, 'order-1', '60.00');
        self::acknowledge($process, 'order-1', '60.00');

        self::assertFalse(self::settled($process));

        self::acknowledge($process, 'order-2', '60.00');
        self::assertCount(1, self::announced($process));

        self::acknowledge($process, 'order-2', '60.00');
        self::assertSame([], self::announced($process));
    }

    #[Test]
    public function aProcessResumedFromItsStoredStateCarriesOnWhereItLeftOff(): void
    {
        $process = new LenderAdvanceReturnProcess();
        self::returned($process, self::allocated(['order-1'], self::target('order-1', '120.00')));

        $resumed = new LenderAdvanceReturnProcess($process->state());
        self::acknowledge($resumed, 'order-1', '120.00');

        self::assertTrue(self::settled($resumed));
    }

    #[Test]
    public function anUnsubscribedMessageIsIgnored(): void
    {
        $process = new LenderAdvanceReturnProcess();

        $process->handle(Delivery::of(self::TYPE, new stdClass(), 'evt-1'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aProcessThatHasHandledNothingHasDecidedNothingToRead(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This process has not handled a message yet, so it has decided nothing.');

        new LenderAdvanceReturnProcess()->reaction();
    }
}
