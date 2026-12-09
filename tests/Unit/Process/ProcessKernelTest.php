<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EffectKey;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackPhase;
use JoelButcher\Billing\Contracts\Process\ProcessEffect;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\RecordingProcess;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;

#[CoversClass(EventId::class)]
#[CoversClass(EffectKey::class)]
#[CoversClass(ProcessReaction::class)]
#[CoversClass(AddressedCommand::class)]
#[CoversClass(ScheduleDeadline::class)]
#[CoversClass(CancelDeadline::class)]
#[CoversClass(ProcessRoute::class)]
#[CoversClass(ProcessFacts::class)]
#[CoversClass(FactRequest::class)]
#[CoversClass(FactKind::class)]
#[CoversClass(AvailableBalance::class)]
#[CoversClass(PendingMovement::class)]
#[CoversClass(ProcessInput::class)]
#[CoversClass(DeadlineFired::class)]
#[CoversClass(ProcessEffect::class)]
#[CoversClass(ProcessRouteKind::class)]
#[CoversClass(SettlementPhase::class)]
#[CoversClass(PrepaymentChargebackPhase::class)]
#[CoversClass(StoredProcess::class)]
final class ProcessKernelTest extends TestCase
{
    private static function processKey(): ProcessStateKey
    {
        return new ProcessStateKey(
            ProcessType::fromString('order_settlement'),
            TenantId::fromString('acme'),
            CorrelationId::fromString('corr-1'),
            'order-1',
        );
    }

    private static function reaction(): ProcessReaction
    {
        return ProcessReaction::forEvent(self::processKey(), EventId::fromString('evt-1'));
    }

    private static function order(): OrderId
    {
        return OrderId::fromString('order-1');
    }

    // ------------------------------------------------------------ EventId --

    #[Test]
    public function anEventIdIsReadFromTheEnvelopeNotThePayload(): void
    {
        $message = new Message(new stdClass(), [Header::EVENT_ID => 'evt-7']);

        self::assertSame('evt-7', EventId::of($message)->value);
    }

    /**
     * @return iterable<non-empty-string, array{mixed}>
     */
    public static function unusableEventIds(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'integer' => [7];
        yield 'array' => [['evt-7']];
    }

    #[Test]
    #[DataProvider('unusableEventIds')]
    public function aMessageWithoutAUsableEventIdCannotBeMadeIdempotent(mixed $value): void
    {
        // Every effect key derives from the event id. Without one, a redelivery is
        // indistinguishable from a new event and money would move twice.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot be made idempotent: message header "__event_id" must be a non-empty string.',
        );

        EventId::of(new Message(new stdClass(), [Header::EVENT_ID => $value]));
    }

    // ------------------------------------------------------- Caused commands --

    #[Test]
    public function anOrdinaryCommandDemandsNoCausation(): void
    {
        $commands = self::reaction()->withCommand(self::order(), new stdClass())->commands();

        self::assertCount(1, $commands);
        self::assertTrue($commands[0]->causation->isNone());
    }

    #[Test]
    public function aCausedCommandNamesTheIdentityItsFactsMustCarryBack(): void
    {
        // For the cases where a fact's own content cannot prove which command produced it: the
        // chargeback restoration re-allocates exactly what the reversal took out, which is exactly what
        // the original capture allocated — same stream, same source, same obligation, same amount.
        $command = new stdClass();

        $commands = self::reaction()->withCausedCommand(self::order(), $command, 'evt-1#restoration')->commands();

        self::assertCount(1, $commands);
        self::assertSame($command, $commands[0]->command);
        self::assertSame(self::order()->toString(), $commands[0]->target->toString());
        self::assertSame('evt-1#restoration', $commands[0]->causation->expect('a caused command names it'));
    }

    #[Test]
    public function aCausedCommandIsKeyedLikeAnyOtherEffect(): void
    {
        // It is an effect first and foremost: at-least-once safety must not depend on how it was built.
        $reaction = self::reaction()->withCausedCommand(self::order(), new stdClass(), 'evt-1#restoration');

        self::assertSame(
            '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:0',
            $reaction->effects()->at(0)->key->value,
        );
    }

    // ------------------------------------------------ ProcessInput::recordedAt --

    #[Test]
    public function theRecordedInstantIsReadFromTheEnvelope(): void
    {
        $input = new ProcessInput(
            self::processKey(),
            self::envelopeRecordedAt('2023-11-14 22:13:20.000000+0000'),
            ProcessFacts::none(),
        );

        self::assertTrue($input->recordedAt()->isEqualTo(Instant::of(1_700_000_000)));
    }

    #[Test]
    public function theRecordedInstantIsStableAcrossRedelivery(): void
    {
        // This is the whole reason a clock may not be read in a handler: re-consuming the same
        // message must not push its deadline further out every time.
        $message = self::envelopeRecordedAt('2023-11-14 22:13:20.000000+0000');
        $first = new ProcessInput(self::processKey(), $message, ProcessFacts::none());
        $second = new ProcessInput(self::processKey(), $message, ProcessFacts::none());

        self::assertTrue($first->recordedAt()->isEqualTo($second->recordedAt()));
    }

    #[Test]
    public function theRecordedInstantKeepsTheSubSecondPartOfTheEnvelope(): void
    {
        // A deadline anchored on the envelope must not move by the fraction of a second the
        // recording time carries, and the instant read here must agree with the one shared
        // conversion every other boundary uses.
        $recordedAt = Instant::of(1_767_225_600, 500_123_000);
        $message = new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
        ])->withTimeOfRecording(Instants::toNative($recordedAt));

        $read = new ProcessInput(self::processKey(), $message, ProcessFacts::none())->recordedAt();

        self::assertTrue($read->isEqualTo($recordedAt));
        self::assertTrue($read->isEqualTo(Instants::fromNative($message->timeOfRecording())));
    }

    #[Test]
    public function aDeliveryFixtureIsRecordedAtTheInstantATestGivesIt(): void
    {
        $recordedAt = Instant::of(1_767_225_600, 500_123_000);

        $input = Delivery::of('order_settlement', new stdClass(), 'evt-1', recordedAt: $recordedAt);

        self::assertTrue($input->recordedAt()->isEqualTo($recordedAt));
    }

    /**
     * @return iterable<non-empty-string, array{mixed}>
     */
    public static function unusableRecordingTimes(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'integer' => [1_700_000_000];
        yield 'array' => [['2023-11-14 22:13:20.000000+0000']];
    }

    #[Test]
    #[DataProvider('unusableRecordingTimes')]
    public function aMessageWithoutAUsableRecordingTimeCannotTimeADeadline(mixed $value): void
    {
        // Guessing the instant would arm a deadline nobody can reproduce, so this is a wiring
        // fault rather than an expected domain failure — exactly as a missing event id is.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot time a deadline: message header "__time_of_recording" must be a non-empty string.',
        );

        new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
            Header::TIME_OF_RECORDING => $value,
            Header::TIME_OF_RECORDING_FORMAT => Message::TIME_OF_RECORDING_FORMAT,
        ]), ProcessFacts::none())->recordedAt();
    }

    #[Test]
    public function theStreamVersionIsReadFromTheEnvelope(): void
    {
        $input = new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
            Header::AGGREGATE_ROOT_VERSION => 7,
        ]), ProcessFacts::none());

        self::assertSame(7, $input->streamVersion());
        self::assertSame(7, new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
            Header::AGGREGATE_ROOT_VERSION => '7',
        ]), ProcessFacts::none())->streamVersion(), 'a store may hand the version back as a string');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableStreamVersions(): iterable
    {
        yield 'missing' => [null];
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'not a number' => ['seven'];
    }

    #[Test]
    #[DataProvider('unusableStreamVersions')]
    public function aMessageWithoutAUsableStreamVersionCannotBeOrdered(mixed $value): void
    {
        // Comparing against a guessed version could drop a newer fact as stale, so a missing
        // version is a wiring fault, exactly as a missing event id is.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot order this fact: message header "__aggregate_root_version" must be a positive integer.',
        );

        new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
            Header::AGGREGATE_ROOT_VERSION => $value,
        ]), ProcessFacts::none())->streamVersion();
    }

    private static function envelopeRecordedAt(string $recordedAt): Message
    {
        return new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
            Header::TIME_OF_RECORDING => $recordedAt,
            Header::TIME_OF_RECORDING_FORMAT => Message::TIME_OF_RECORDING_FORMAT,
        ]);
    }

    // ---------------------------------------------------------- EffectKey --

    #[Test]
    public function anEffectKeyIsDerivedFromTheProcessTheEventAndTheOrdinal(): void
    {
        // Length-prefixed for the same reason ProcessStateKey is: no component's
        // content may be mistakable for a separator.
        self::assertSame(
            '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:0',
            EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 0)->value,
        );
    }

    #[Test]
    public function effectKeysAreStableAcrossRehandlingTheSameEvent(): void
    {
        // The whole point: re-handling after a crash produces byte-identical keys,
        // so the applier recognises effects it already performed.
        self::assertSame(
            EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 2)->value,
            EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 2)->value,
        );
    }

    #[Test]
    public function effectKeysDifferByOrdinalEventAndProcess(): void
    {
        $base = EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 0)->value;

        self::assertNotSame($base, EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 1)->value);
        self::assertNotSame($base, EffectKey::of(self::processKey(), EventId::fromString('evt-2'), 0)->value);
        self::assertNotSame(
            $base,
            EffectKey::of(self::processKey()->withScope('order-2'), EventId::fromString('evt-1'), 0)->value,
        );
    }

    #[Test]
    public function anEffectOrdinalCannotBeNegative(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An effect ordinal cannot be negative.');

        EffectKey::of(self::processKey(), EventId::fromString('evt-1'), -1);
    }

    // ---------------------------------------------------- ProcessReaction --

    #[Test]
    public function anEmptyReactionCarriesNothing(): void
    {
        $reaction = self::reaction();

        self::assertTrue($reaction->isEmpty());
        self::assertCount(0, $reaction->effects());
        self::assertSame([], $reaction->commands());
        self::assertSame([], $reaction->deadlines());
        self::assertSame([], $reaction->notifications());
    }

    #[Test]
    public function everyEffectIsKeyedInTheOrderItWasDecided(): void
    {
        // ONE ordered list, because relative order is load-bearing: cancelling a
        // deadline before scheduling its replacement is not the same as the reverse.
        $reaction = self::reaction()
            ->withCancelledDeadline(DeadlineId::fromString('deadline-1'))
            ->withCommand(self::order(), new ResumeSettlement())
            ->withScheduledDeadline(DeadlineId::fromString('deadline-2'), Instant::of(1_700_000_000))
            ->withNotification(new stdClass());

        self::assertCount(4, $reaction->effects());
        self::assertSame(
            [
                '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:0',
                '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:1',
                '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:2',
                '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:3',
            ],
            Vec\map($reaction->effects()->toArray(), static fn($effect): string => $effect->key->value),
        );
        self::assertInstanceOf(CancelDeadline::class, $reaction->effects()->at(0)->effect);
        self::assertInstanceOf(AddressedCommand::class, $reaction->effects()->at(1)->effect);
        self::assertInstanceOf(ScheduleDeadline::class, $reaction->effects()->at(2)->effect);
        self::assertInstanceOf(stdClass::class, $reaction->effects()->at(3)->effect);
        self::assertFalse($reaction->isEmpty());
    }

    #[Test]
    public function aReactionIsImmutable(): void
    {
        $reaction = self::reaction();

        $reaction->withCommand(self::order(), new SuspendSettlement());

        self::assertTrue($reaction->isEmpty());
    }

    #[Test]
    public function theTypedViewsProjectTheOneOrderedList(): void
    {
        $reaction = self::reaction()
            ->withCommand(self::order(), new SuspendSettlement())
            ->withCancelledDeadline(DeadlineId::fromString('deadline-1'))
            ->withNotification(new stdClass());

        self::assertCount(1, $reaction->commands());
        self::assertCount(1, $reaction->deadlines());
        self::assertCount(1, $reaction->notifications());
        self::assertSame('order-1', $reaction->commands()[0]->target->toString());
        self::assertInstanceOf(SuspendSettlement::class, $reaction->commands()[0]->command);
        self::assertTrue($reaction->deadlines()[0]->id()->equals(DeadlineId::fromString('deadline-1')));
    }

    #[Test]
    public function aScheduledDeadlineFiresBackIntoTheProcessThatArmedIt(): void
    {
        // The firing must return to the saga, not go straight to an aggregate: only the saga
        // knows whether the deadline it holds is still the one that fired, and a command
        // applied straight from the scheduler would expire an order paid seconds earlier.
        $reaction = self::reaction()
            ->withScheduledDeadline(DeadlineId::fromString('deadline-2'), Instant::of(1_700_000_000));

        $scheduled = $reaction->deadlines()[0];

        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->id()->equals(DeadlineId::fromString('deadline-2')));
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(1_700_000_000)));
        self::assertTrue($scheduled->process->equals(self::processKey()));

        $firing = $scheduled->firing();

        self::assertTrue($firing->deadline->equals(DeadlineId::fromString('deadline-2')));
        self::assertTrue($firing->firedAt->isEqualTo(Instant::of(1_700_000_000)));
        self::assertSame([], $reaction->commands(), 'arming commands no aggregate');
    }

    // ------------------------------------------------------- ProcessRoute --

    #[Test]
    public function anUnroutableMessageReachesNoProcess(): void
    {
        $route = ProcessRoute::none();

        self::assertSame(ProcessRouteKind::None, $route->kind);
        self::assertSame([], $route->scopes);
    }

    #[Test]
    public function aScopedRouteFansOutToOneInstancePerScope(): void
    {
        $route = ProcessRoute::scopes('order-1', 'order-2');

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame(['order-1', 'order-2'], $route->scopes);
    }

    #[Test]
    public function aScopedRouteWithNoScopesIsTheSameAsUnroutable(): void
    {
        self::assertSame(ProcessRouteKind::None, ProcessRoute::scopes()->kind);
    }

    #[Test]
    public function aWorkflowRouteReachesEveryInstanceUnderTheCorrelation(): void
    {
        // For events whose payload names no order — `billing.payment.captured` carries
        // none — the runner cannot know the scopes, so it
        // delivers to all of them and each process verifies identity itself.
        $route = ProcessRoute::everyScopeInWorkflow();

        self::assertSame(ProcessRouteKind::Workflow, $route->kind);
        self::assertSame([], $route->scopes);
    }

    #[Test]
    public function anUnscopedRouteAddressesTheSingleInstanceOfAWorkflow(): void
    {
        $route = ProcessRoute::workflowItself();

        self::assertSame(ProcessRouteKind::Unscoped, $route->kind);
        self::assertSame([], $route->scopes);
    }

    // ------------------------------------------------------- ProcessFacts --

    private static function target(string $order, string $amount): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($amount, 'GBP'),
        );
    }

    private static function outstandingFor(string ...$orders): FactRequest
    {
        return FactRequest::outstanding(...Vec\map($orders, static fn(string $id): OrderId => OrderId::fromString(
            $id,
        )));
    }

    #[Test]
    public function aRequestNamesTheBoundItWantsNotJustTheOrders(): void
    {
        // A bare order list cannot say which figure is wanted, and the two differ on any
        // order funded by more than one source.
        $outstanding = self::outstandingFor('order-1');
        $perSource = FactRequest::allocatedBy('lender_advance:advance-1', OrderId::fromString('order-1'));

        self::assertSame(FactKind::Outstanding, $outstanding->kind);
        self::assertTrue($outstanding->fundingSource->isNone());
        self::assertSame(FactKind::AllocatedBySource, $perSource->kind);
        self::assertSame('lender_advance:advance-1', $perSource->fundingSource->unwrapOr(null));
        self::assertFalse($outstanding->matches($perSource));
        self::assertFalse($perSource->matches($outstanding));
        self::assertTrue($outstanding->matches(self::outstandingFor('order-1')));
    }

    #[Test]
    public function aSourceSpecificRequestMustNameItsSource(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A source-specific fact request must name a funding source.');

        FactRequest::allocatedBy('', OrderId::fromString('order-1'));
    }

    #[Test]
    public function requestsDifferOnTheirOrdersAndTheirPriority(): void
    {
        self::assertFalse(self::outstandingFor('order-1')->matches(self::outstandingFor('order-1', 'order-2')));
        self::assertFalse(
            self::outstandingFor('order-1', 'order-2')->matches(self::outstandingFor('order-2', 'order-1')),
            'priority order is part of the question — a distribution fills targets in it',
        );
        self::assertTrue(self::outstandingFor()->isEmpty());
        self::assertFalse(self::outstandingFor('order-1')->isEmpty());
    }

    #[Test]
    public function factsAnswerInTheOrderTheyWereAskedFor(): void
    {
        $request = self::outstandingFor('order-1', 'order-2');
        $facts = ProcessFacts::forRequest(
            $request,
            self::target('order-2', '50.00'),
            self::target('order-1', '120.00'),
        );

        $answer = $facts->answer($request);

        self::assertTrue($answer->isSome());
        self::assertSame(
            ['order-1', 'order-2'],
            Vec\map(
                $answer->expect('the facts answer the request they were built for'),
                static fn(ObligationTarget $target): string => $target->order->value,
            ),
        );
    }

    #[Test]
    public function factsThatAnswerADifferentQuestionAnswerNothing(): void
    {
        // The gate on moving money. A wrong-bound or incomplete answer is not a smaller
        // truth — it is a different number, and a plan built on it moves the wrong money.
        $facts = ProcessFacts::forRequest(self::outstandingFor('order-1'), self::target('order-1', '120.00'));

        self::assertTrue($facts->answer(self::outstandingFor('order-1', 'order-2'))->isNone(), 'incomplete');
        self::assertTrue(
            $facts->answer(FactRequest::allocatedBy('lender_advance:a', OrderId::fromString('order-1')))->isNone(),
            'wrong bound',
        );
        self::assertTrue($facts->answer(self::outstandingFor())->isNone(), 'nothing was asked');
        self::assertTrue(ProcessFacts::none()->answer(self::outstandingFor('order-1'))->isNone(), 'nothing answered');
    }

    #[Test]
    public function factsMissingOneOfTheOrdersTheyWereResolvedForAnswerNothing(): void
    {
        // The projection was asked about both orders and came back with one. A plan built on
        // the subset would under-distribute, and no downstream cap could detect it — so the
        // partial answer is refused outright rather than quietly narrowed.
        $request = self::outstandingFor('order-1', 'order-2');
        $partial = ProcessFacts::forRequest($request, self::target('order-1', '120.00'));

        self::assertTrue($partial->answer($request)->isNone());
    }

    #[Test]
    public function factsKnowWhichOrdersTheyCover(): void
    {
        $facts = ProcessFacts::forRequest(self::outstandingFor('order-1'), self::target('order-1', '120.00'));

        self::assertTrue($facts->cover(OrderId::fromString('order-1')));
        self::assertFalse($facts->cover(OrderId::fromString('order-1'), OrderId::fromString('order-2')));
        self::assertTrue(ProcessFacts::none()->cover());
    }

    private static function availableFor(string $order, string $amount, string $balance = 'balance-1'): AvailableBalance
    {
        return new AvailableBalance(
            OrderId::fromString($order),
            CustomerBalanceId::fromString($balance),
            Money::of($amount, 'GBP'),
        );
    }

    private static function balanceFor(string ...$orders): FactRequest
    {
        return FactRequest::availableBalance(...Vec\map($orders, static fn(string $id): OrderId => OrderId::fromString(
            $id,
        )));
    }

    #[Test]
    public function aBalanceRequestAsksItsOwnBoundAndNamesNoFundingSource(): void
    {
        // The order is the key, never a customer or a balance stream: which balance an order
        // draws on — and which currency it draws in — is a read-side resolution, so the saga
        // asks the only identity it actually holds.
        $request = self::balanceFor('order-1');

        self::assertSame(FactKind::AvailableBalance, $request->kind);
        self::assertSame('available_balance', $request->kind->value);
        self::assertTrue($request->fundingSource->isNone());
        self::assertSame(['order-1'], Vec\map($request->orders, static fn(OrderId $o): string => $o->value));
        self::assertTrue($request->matches(self::balanceFor('order-1')));
        self::assertFalse($request->matches(self::outstandingFor('order-1')));
        self::assertFalse(self::outstandingFor('order-1')->matches($request));
    }

    #[Test]
    public function anAvailableBalanceCarriesBothTheMoneyAndTheStreamToDrawItFrom(): void
    {
        // Half an answer is useless: a saga told only "40.00 is available" has nothing to
        // address `ApplyBalanceToOrder` to, and a saga told only the stream cannot bound
        // its offer. The order→balance link stays entirely read-side because of this pair.
        $available = self::availableFor('order-1', '40.00');

        self::assertSame('order-1', $available->order->value);
        self::assertSame('balance-1', $available->balance->value);
        self::assertTrue($available->available->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function anAvailableBalanceCannotBeNegative(): void
    {
        // A negative available balance is a broken projection, not a debt the saga may plan
        // around: min(negative, due) would command a negative application.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An available balance cannot be negative.');

        new AvailableBalance(
            OrderId::fromString('order-1'),
            CustomerBalanceId::fromString('balance-1'),
            Money::of('-0.01', 'GBP'),
        );
    }

    #[Test]
    public function balanceFactsAnswerInTheOrderTheyWereAskedFor(): void
    {
        $request = self::balanceFor('order-1', 'order-2');
        $facts = ProcessFacts::forBalances(
            $request,
            self::availableFor('order-2', '50.00'),
            self::availableFor('order-1', '40.00'),
        );

        $answer = $facts->balances($request);

        self::assertTrue($answer->isSome());
        self::assertSame(
            ['order-1', 'order-2'],
            Vec\map(
                $answer->expect('the facts answer the request they were built for'),
                static fn(AvailableBalance $available): string => $available->order->value,
            ),
        );
    }

    #[Test]
    public function balanceFactsThatAnswerADifferentQuestionAnswerNothing(): void
    {
        // Same gate as the obligation bound, and for the same reason: an answer to another
        // question is a different number, and drawing on it moves the wrong money.
        $facts = ProcessFacts::forBalances(self::balanceFor('order-1'), self::availableFor('order-1', '40.00'));

        self::assertTrue($facts->balances(self::balanceFor('order-1', 'order-2'))->isNone(), 'incomplete');
        self::assertTrue($facts->balances(self::outstandingFor('order-1'))->isNone(), 'wrong bound');
        self::assertTrue($facts->balances(self::balanceFor())->isNone(), 'nothing was asked');
        self::assertTrue(ProcessFacts::none()->balances(self::balanceFor('order-1'))->isNone(), 'nothing answered');
    }

    #[Test]
    public function theTwoAnswerSlotsNeverStandInForOneAnother(): void
    {
        // The slots are separate storage, not two readings of one map: obligations resolved
        // for an outstanding question must not surface as a balance, and vice versa, even
        // when the orders line up.
        $obligations = ProcessFacts::forRequest(self::outstandingFor('order-1'), self::target('order-1', '120.00'));
        $balances = ProcessFacts::forBalances(self::balanceFor('order-1'), self::availableFor('order-1', '40.00'));

        self::assertTrue($obligations->balances(self::outstandingFor('order-1'))->isNone());
        self::assertTrue($balances->answer(self::balanceFor('order-1'))->isNone());
        self::assertFalse($balances->cover(OrderId::fromString('order-1')), 'coverage is an obligation question');
        self::assertSame([], $balances->all());
    }

    #[Test]
    public function theLastBalanceForAnOrderWins(): void
    {
        $request = self::balanceFor('order-1');
        $facts = ProcessFacts::forBalances(
            $request,
            self::availableFor('order-1', '10.00'),
            self::availableFor('order-1', '40.00'),
        );
        $answer = $facts->balances($request)->expect('the facts answer their own request');

        self::assertTrue($answer[0]->available->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function theLastFactForAnOrderWins(): void
    {
        // A resolver answering twice for one order is a bug, but silently keeping the stale
        // first answer would be worse than keeping the freshest.
        $request = self::outstandingFor('order-1');
        $facts = ProcessFacts::forRequest(
            $request,
            self::target('order-1', '10.00'),
            self::target('order-1', '120.00'),
        );
        $answer = $facts->answer($request)->expect('the facts answer their own request');

        self::assertTrue($answer[0]->amount->isEqualTo(Money::of('120.00', 'GBP')));
    }

    // ------------------------------------------------------- ProcessInput --

    #[Test]
    public function anInputBundlesTheEnvelopeTheFactsAndTheProcessIdentity(): void
    {
        $message = new Message(new stdClass(), [
            MessageHeaders::TENANT_ID => 'acme',
            MessageHeaders::CORRELATION_ID => 'corr-1',
            Header::EVENT_ID => 'evt-1',
        ]);

        $input = new ProcessInput(self::processKey(), $message, ProcessFacts::none());

        self::assertSame($message, $input->message);
        self::assertSame('evt-1', $input->eventId()->value);
        self::assertSame('order-1', $input->scope()->unwrapOr(null));
        self::assertSame($input->eventId()->value, $input->eventId()->value);
    }

    #[Test]
    public function anInputWithoutAScopeReportsNone(): void
    {
        $input = new ProcessInput(
            new ProcessStateKey(
                ProcessType::fromString('lender_advance'),
                TenantId::fromString('acme'),
                CorrelationId::fromString('corr-1'),
            ),
            new Message(new stdClass(), [Header::EVENT_ID => 'evt-1']),
            ProcessFacts::none(),
        );

        self::assertTrue($input->scope()->isNone());
    }

    #[Test]
    public function anInputMintsTheEmptyReactionForItsOwnEvent(): void
    {
        $input = new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
        ]), ProcessFacts::none());

        self::assertTrue($input->emptyReaction()->isEmpty());
        self::assertSame(
            '42:16:order_settlement4:acme6:corr-17:order-15:evt-11:0',
            $input->emptyReaction()->withNotification(new stdClass())->effects()->at(0)->key->value,
        );
    }

    // ------------------------------------------------------ DeadlineFired --

    #[Test]
    public function effectKeysCompareByValue(): void
    {
        $key = EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 0);

        self::assertTrue($key->equals(EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 0)));
        self::assertFalse($key->equals(EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 1)));
    }

    #[Test]
    public function factsExposeEverythingTheyResolved(): void
    {
        $facts = ProcessFacts::forRequest(
            self::outstandingFor('order-1', 'order-2'),
            self::target('order-1', '120.00'),
            self::target('order-2', '50.00'),
        );

        self::assertSame(
            ['order-1', 'order-2'],
            Vec\map($facts->all(), static fn(ObligationTarget $target): string => $target->order->value),
        );
        self::assertSame([], ProcessFacts::none()->all());
    }

    #[Test]
    public function anInputDerivesReplaySafeIdentitiesFromItsEvent(): void
    {
        // No generator anywhere: the same event always names the same resource, so a
        // replay cannot mint a second deadline for work already scheduled.
        $input = new ProcessInput(self::processKey(), new Message(new stdClass(), [
            Header::EVENT_ID => 'evt-1',
        ]), ProcessFacts::none());

        self::assertSame('evt-1#payment-deadline', $input->derivedIdentity('payment-deadline'));
        self::assertSame('evt-1#cooling-off', $input->derivedIdentity('cooling-off'));
    }

    #[Test]
    public function aStoredProcessCarriesTheVersionItWasReadAt(): void
    {
        $process = new RecordingProcess();
        $stored = new StoredProcess($process, 4);

        self::assertSame($process, $stored->process);
        self::assertSame(4, $stored->version);
    }

    #[Test]
    public function anEffectPairsItsKeyWithWhatItDecided(): void
    {
        $command = AddressedCommand::of(self::order(), new SuspendSettlement());
        $key = EffectKey::of(self::processKey(), EventId::fromString('evt-1'), 0);

        $effect = new ProcessEffect($key, $command);

        self::assertSame($key, $effect->key);
        self::assertSame($command, $effect->effect);
    }

    #[Test]
    public function theProcessVocabularyKeepsItsWireValuesStable(): void
    {
        // These enums are persisted in process state, so a renamed case must never change
        // its backing value — that would orphan every live process.
        self::assertSame(
            ['none', 'unscoped', 'scoped', 'workflow'],
            Vec\map(ProcessRouteKind::cases(), static fn(ProcessRouteKind $kind): string => $kind->value),
        );
        self::assertSame(
            ['collecting', 'awaiting_allocation', 'expiring', 'paid', 'complete'],
            Vec\map(SettlementPhase::cases(), static fn(SettlementPhase $phase): string => $phase->value),
        );
        self::assertSame(
            ['unstarted', 'watching', 'awaiting_balance', 'recovering', 'recovered', 'restoring'],
            Vec\map(
                PrepaymentChargebackPhase::cases(),
                static fn(PrepaymentChargebackPhase $phase): string => $phase->value,
            ),
        );
    }

    #[Test]
    public function aFiredDeadlineNamesWhichDeadlineFiredAndWhen(): void
    {
        $fired = new DeadlineFired(DeadlineId::fromString('deadline-1'), Instant::of(1_700_000_000));

        self::assertTrue($fired->deadline->equals(DeadlineId::fromString('deadline-1')));
        self::assertTrue($fired->firedAt->isEqualTo(Instant::of(1_700_000_000)));
    }

    #[Test]
    public function aCommandCannotBeRecordedAsANotification(): void
    {
        // Classification is by instanceof at drain time, so this would be applied, not published.
        $reaction = ProcessReaction::forEvent(self::processKey(), EventId::fromString('evt-1'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot be recorded as a notification');

        $reaction->withNotification(AddressedCommand::of(OrderId::fromString('order-1'), new stdClass()));
    }

    #[Test]
    public function aDeadlineInstructionCannotBeRecordedAsANotification(): void
    {
        $reaction = ProcessReaction::forEvent(self::processKey(), EventId::fromString('evt-1'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot be recorded as a notification');

        $reaction->withNotification(CancelDeadline::of(DeadlineId::fromString('dl-1')));
    }
}
