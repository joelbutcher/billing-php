<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Process\LenderAdvanceProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceSource;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;
use stdClass;

#[CoversClass(LenderAdvanceProcess::class)]
#[CoversClass(LenderAdvanceState::class)]
#[CoversClass(LenderAdvanceSource::class)]
final class LenderAdvanceProcessTest extends TestCase
{
    private const string TYPE = 'lender_advance';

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
     */
    private static function funded(array $orders = ['order-1'], string $amount = '120.00'): LenderAdvanceFunded
    {
        return new LenderAdvanceFunded(
            Provider::fromString('acme_lender'),
            new Vector(Vec\map($orders, OrderId::fromString(...))),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
            TransactionId::fromString('txn-advance'),
            Instant::of(1_700_000_000),
        );
    }

    private static function target(string $order, string $outstanding): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($outstanding, 'GBP'),
        );
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function outstanding(array $orders, ObligationTarget ...$targets): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::outstanding(...Vec\map($orders, OrderId::fromString(...))),
            ...$targets,
        );
    }

    /**
     * @param list<non-empty-string> $orders
     */
    private static function fund(
        LenderAdvanceProcess $process,
        ProcessFacts $facts,
        array $orders = ['order-1'],
        string $amount = '120.00',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            self::funded($orders, $amount),
            'evt-funded',
            self::advance(),
            'advance-1',
            $facts,
        ));
    }

    private static function recorded(
        LenderAdvanceProcess $process,
        string $order,
        string $amount,
        string $eventId = 'evt-recorded',
        ?FundingSourceRef $source = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                $source ?? self::source(),
                Money::of($amount, 'GBP'),
                ObligationRef::forOrder(OrderId::fromString($order)),
            ),
            "{$eventId}-{$order}",
            AllocationId::fromString("alloc-{$order}"),
        ));
    }

    private static function spilled(LenderAdvanceProcess $process, string $order, string $excess): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationOverpaymentDetected(self::source(), Money::of($excess, 'GBP')),
            "evt-spilled-{$order}",
            AllocationId::fromString("alloc-{$order}"),
        ));
    }

    #[Test]
    public function itIsStoredUnderItsStableProcessType(): void
    {
        self::assertSame('lender_advance', LenderAdvanceProcess::type()->value);
    }

    #[Test]
    public function itSubscribesToTheFundingAndTheAllocationAcknowledgements(): void
    {
        self::assertSame(
            [
                LenderAdvanceFunded::class => MessageHeaders::CORRELATION_ID,
                AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
                AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
            ],
            LenderAdvanceProcess::correlateBy(),
        );
    }

    #[Test]
    public function oneAdvanceIsOneProcessInstance(): void
    {
        $funded = LenderAdvanceProcess::route(new Message(self::funded(), [
            \EventSauce\EventSourcing\Header::AGGREGATE_ROOT_ID => self::advance(),
        ]));

        self::assertSame(ProcessRouteKind::Scoped, $funded->kind);
        self::assertSame(['advance-1'], $funded->scopes);
        self::assertSame(ProcessRouteKind::None, LenderAdvanceProcess::route(new Message(self::funded()))->kind);
        self::assertSame(
            ProcessRouteKind::Workflow,
            LenderAdvanceProcess::route(new Message(
                new AllocationRecorded(
                    self::source(),
                    Money::of('1.00', 'GBP'),
                    ObligationRef::forOrder(OrderId::fromString('order-1')),
                ),
            ))->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            LenderAdvanceProcess::route(new Message(
                new AllocationOverpaymentDetected(self::source(), Money::of('1.00', 'GBP')),
            ))->kind,
        );
        self::assertSame(ProcessRouteKind::None, LenderAdvanceProcess::route(new Message(new stdClass()))->kind);
    }

    #[Test]
    public function itAsksWhatEachOrderStillOwesInTheAdvancesPriority(): void
    {
        $request = new LenderAdvanceProcess()
            ->requires(new Message(self::funded(['order-2', 'order-1'])))
            ->unwrapOr(null);

        self::assertInstanceOf(FactRequest::class, $request);
        self::assertSame(FactKind::Outstanding, $request->kind);
        self::assertSame(
            ['order-2', 'order-1'],
            Vec\map($request->orders, static fn(OrderId $order): string => $order->value),
        );
        self::assertTrue(
            new LenderAdvanceProcess()
                ->requires(new Message(new stdClass()))
                ->isNone(),
        );
    }

    #[Test]
    public function fundingOffersTheAdvanceToTheOrderLikeACapturedPayment(): void
    {
        $process = new LenderAdvanceProcess();

        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertTrue($commands[0]->causation->isNone());
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(self::source()));
        self::assertTrue($commands[0]->command->offered->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertFalse($process->isComplete());

        $state = $process->state();

        self::assertTrue($state->advance->isSomeAnd(static fn(LenderAdvanceId $id): bool => $id->equals(
            self::advance(),
        )));
        self::assertSame('txn-advance', $state->fact->expect('the advance is known')->value);
        self::assertTrue($state->claimed->expect('claimed')->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($state->commanded->expect('commanded')->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($state->movedAt->expect('moved at')->isEqualTo(Instant::of(1_700_000_000)));
        self::assertTrue($state->causation->isNone());
        self::assertTrue($state->kind->isNone(), 'An advance is no return, so it has no return kind.');
    }

    #[Test]
    public function anAdvanceOverTwoOrdersFillsTheFirstAndGivesTheLastTheRest(): void
    {
        $process = new LenderAdvanceProcess();

        self::fund(
            $process,
            self::outstanding(
                ['order-1', 'order-2'],
                self::target('order-1', '500.00'),
                self::target('order-2', '300.00'),
            ),
            ['order-1', 'order-2'],
            '850.00',
        );

        $offers = Vec\map($process->reaction()->commands(), static fn($command): array => [
            $command->target->toString(),
            $command->command instanceof AllocateFunding ? $command->command->offered->getAmount()->__toString() : '',
        ]);

        self::assertSame(
            [
                ['alloc-order-1', '500.00'],
                ['alloc-order-2', '350.00'],
            ],
            $offers,
        );
    }

    #[Test]
    public function anOrderTheAdvanceNeverReachesIsNotWaitedOn(): void
    {
        $process = new LenderAdvanceProcess();

        self::fund(
            $process,
            self::outstanding(
                ['order-1', 'order-2'],
                self::target('order-1', '500.00'),
                self::target('order-2', '300.00'),
            ),
            ['order-1', 'order-2'],
            '400.00',
        );

        self::assertCount(1, $process->reaction()->commands());
        self::assertSame(['alloc-order-1'], Vec\keys($process->state()->awaiting));

        self::recorded($process, 'order-1', '400.00');

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function anOrderThatAlreadyOwesNothingIsSkippedWithoutStoppingTheRest(): void
    {
        $process = new LenderAdvanceProcess();

        self::fund(
            $process,
            self::outstanding(
                ['order-1', 'order-2'],
                self::target('order-1', '0.00'),
                self::target('order-2', '300.00'),
            ),
            ['order-1', 'order-2'],
            '300.00',
        );

        self::assertSame(['alloc-order-2'], Vec\keys($process->state()->awaiting));
        self::assertSame('alloc-order-2', $process->reaction()->commands()[0]->target->toString());
    }

    #[Test]
    public function aPartlyAccountedStreamKeepsWaitingAlongsideTheOthers(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund(
            $process,
            self::outstanding(
                ['order-1', 'order-2'],
                self::target('order-1', '500.00'),
                self::target('order-2', '300.00'),
            ),
            ['order-1', 'order-2'],
            '800.00',
        );

        self::recorded($process, 'order-1', '200.00');

        self::assertSame(['alloc-order-1', 'alloc-order-2'], Vec\keys($process->state()->awaiting));
        self::assertTrue($process->state()->awaiting('alloc-order-2')->isSome());
    }

    #[Test]
    public function itCompletesOnlyOnceEveryStreamHasAccountedForItsOffer(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund(
            $process,
            self::outstanding(
                ['order-1', 'order-2'],
                self::target('order-1', '500.00'),
                self::target('order-2', '300.00'),
            ),
            ['order-1', 'order-2'],
            '850.00',
        );

        self::recorded($process, 'order-1', '500.00');
        self::assertFalse($process->isComplete());

        self::recorded($process, 'order-2', '300.00');
        self::assertFalse($process->isComplete(), 'the 50.00 spill is still unaccounted for');

        self::spilled($process, 'order-2', '50.00');

        self::assertTrue($process->isComplete());
        self::assertSame(
            ['order-1', 'order-2'],
            Vec\map($process->state()->accountedOrders(), static fn(OrderId $order): string => $order->value),
        );
    }

    #[Test]
    public function aRedeliveredPartialAllocationNeitherDoubleCountsNorResolvesEarly(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        self::recorded($process, 'order-1', '60.00');
        self::recorded($process, 'order-1', '60.00');

        self::assertFalse($process->isComplete());
        self::assertTrue(
            $process
                ->state()
                ->awaiting('alloc-order-1')
                ->expect('still outstanding')
                ->recorded->isEqualTo(Money::of('60.00', 'GBP')),
        );
    }

    #[Test]
    public function anotherSourcesAllocationIsNotTheAdvances(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        self::recorded($process, 'order-1', '120.00', source: FundingSourceRef::capturedPayment('payment-1'));

        self::assertFalse($process->isComplete());
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function anAllocationOnAStreamThatIsNotAnAllocationIsIgnored(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                self::source(),
                Money::of('120.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString('order-1')),
            ),
            'evt-recorded',
            self::advance(),
        ));

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function anAllocationOnAStreamTheAdvanceWasNeverOfferedToIsIgnored(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));
        $before = $process->state();

        self::recorded($process, 'order-9', '120.00');

        self::assertSame($before, $process->state());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function anAllocationBeforeTheFundingIsIgnored(): void
    {
        $process = new LenderAdvanceProcess();

        self::recorded($process, 'order-1', '120.00');

        self::assertFalse($process->state()->isStarted());
        self::assertFalse($process->isComplete());
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aRedeliveredFundingDoesNotAllocateTwice(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));
        $before = $process->state();

        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($before, $process->state());
    }

    #[Test]
    public function factsThatDoNotAnswerTheQuestionMoveNothingAndAreAskedAgain(): void
    {
        $process = new LenderAdvanceProcess();

        // A per-source bound is not what is still owed.
        self::fund($process, ProcessFacts::forRequest(
            FactRequest::allocatedBy('lender_advance:advance-1', OrderId::fromString('order-1')),
            self::target('order-1', '120.00'),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());

        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        self::assertCount(1, $process->reaction()->commands());
    }

    #[Test]
    public function aFundingRecordedOnNoAdvanceMovesNothing(): void
    {
        $process = new LenderAdvanceProcess();

        $process->handle(Delivery::of(
            self::TYPE,
            self::funded(),
            'evt-funded',
            OrderId::fromString('order-1'),
            facts: self::outstanding(['order-1'], self::target('order-1', '120.00')),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function aProcessResumedFromItsStoredStateCarriesOnWhereItLeftOff(): void
    {
        $process = new LenderAdvanceProcess();
        self::fund($process, self::outstanding(['order-1'], self::target('order-1', '120.00')));

        $resumed = new LenderAdvanceProcess($process->state());
        self::recorded($resumed, 'order-1', '120.00');

        self::assertTrue($resumed->isComplete());
    }

    #[Test]
    public function anUnsubscribedMessageIsIgnored(): void
    {
        $process = new LenderAdvanceProcess();

        $process->handle(Delivery::of(self::TYPE, new stdClass(), 'evt-1'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aProcessThatHasHandledNothingHasDecidedNothingToRead(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This process has not handled a message yet, so it has decided nothing.');

        new LenderAdvanceProcess()->reaction();
    }

    #[Test]
    public function anAdvanceIsNamedAfterItsOwnStream(): void
    {
        $source = LenderAdvanceSource::of(self::advance());

        self::assertSame('lender_advance:advance-1', $source->key());
        self::assertSame('advance-1', $source->reference);
    }
}
