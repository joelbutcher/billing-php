<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\DirectDebitCollectionProcess;
use JoelButcher\Billing\Core\Process\Notification\CollectionUnallocated;
use JoelButcher\Billing\Core\Process\Notification\DirectDebitConfirmationOverdue;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(DirectDebitCollectionProcess::class)]
#[CoversClass(PaymentCollectionState::class)]
#[CoversClass(DirectDebitConfirmationOverdue::class)]
#[CoversClass(CollectionUnallocated::class)]
final class DirectDebitCollectionProcessTest extends TestCase
{
    private const int SUBMITTED_AT = Delivery::DEFAULT_RECORDED_AT;

    private const string TYPE = 'direct_debit_collection';

    private const string PAYMENT = 'payment-1';

    private const string ORDER = 'order-1';

    #[Test]
    public function it_arms_the_expected_confirmation_window_when_the_collection_is_submitted(): void
    {
        $process = self::submitted();

        $deadlines = $process->reaction()->deadlines();

        self::assertCount(1, $deadlines);
        $scheduled = $deadlines[0];
        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::SUBMITTED_AT)->plus(Duration::ofDays(5))));
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
    }

    #[Test]
    public function it_does_not_re_arm_the_window_when_the_submission_is_redelivered(): void
    {
        $process = self::submitted();

        $process->handle(self::deliver(
            new PaymentSubmitted(self::reference()),
            'evt-submitted',
            recordedAt: Instant::of(self::SUBMITTED_AT + 86_400),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function a_submission_redelivered_after_the_window_fired_does_not_re_arm_it(): void
    {
        // The interleaved case. Guarding on the deadline was not enough: `deadlinePassed()` RELEASES
        // it when it fires, so afterwards it is `None` again and a redelivered submission re-armed
        // the very window that had already escalated — under the same derived id, so the next firing
        // matched and raised a SECOND overdue notification. That firing arrives under a new event
        // id, so effect-key idempotency does not absorb it.
        $process = self::submitted();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::SUBMITTED_AT)->plus(Duration::ofDays(5));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));
        self::assertCount(1, $process->reaction()->notifications(), 'Arrange: the window escalates once.');

        // The submission is redelivered after the window has fired and been released.
        $process->handle(self::deliver(
            new PaymentSubmitted(self::reference()),
            'evt-submitted-again',
            recordedAt: Instant::of(self::SUBMITTED_AT + 86_400),
        ));

        self::assertTrue($process->reaction()->isEmpty(), 'A redelivered submission must decide nothing.');

        // And the fired window cannot escalate a second time.
        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired-again'));

        self::assertSame([], $process->reaction()->notifications(), 'A released window must not escalate twice.');
    }

    #[Test]
    public function it_ignores_a_payment_that_is_not_mandate_based(): void
    {
        $process = self::process();

        // The instant and recurring lifecycles never reach Submitted, and auth-capture is
        // the AuthCaptureProcess's business.
        $process->handle(self::deliver(self::initiated(family: MethodFamily::AuthCapture), 'evt-initiated'));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_ignores_a_collection_that_funds_no_order(): void
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(order: null), 'evt-initiated'));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_ignores_a_payment_fact_addressed_to_a_different_payment(): void
    {
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            self::initiated(),
            'evt-initiated',
            PaymentId::fromString('payment-2'),
            self::PAYMENT,
        ));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_does_not_arm_a_window_for_a_process_that_never_saw_its_payment(): void
    {
        $process = self::process();
        $process->handle(self::deliver(new PaymentSubmitted(self::reference()), 'evt-submitted'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_allocates_a_confirmed_collection_as_an_ordinary_captured_payment(): void
    {
        $process = self::submitted();
        self::confirm($process);

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(FundingSourceKind::CapturedPayment, $command->source->kind);
        self::assertSame(self::PAYMENT, $command->source->reference);
        self::assertTrue($command->offered->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->capacity->funded->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->capacity->alreadyAllocated->isZero());
    }

    #[Test]
    public function it_asks_the_outstanding_bound_for_a_confirmation_and_nothing_otherwise(): void
    {
        $process = self::submitted();

        $request = $process
            ->requires(self::deliver(self::confirmed(), 'evt-confirmed')->message)
            ->expect('a confirmation always asks for a bound');

        self::assertSame(FactKind::Outstanding, $request->kind);
        self::assertTrue(
            $process->requires(self::deliver(new PaymentSubmitted(self::reference()), 'evt-s')->message)->isNone(),
        );
    }

    #[Test]
    public function it_stands_the_window_down_on_confirmation_but_waits_for_the_allocation(): void
    {
        $process = self::submitted();
        $armed = self::armedDeadline($process);

        self::confirm($process);

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertInstanceOf(CancelDeadline::class, $cancelled[0]);
        self::assertTrue($cancelled[0]->id()->equals($armed));

        self::assertSame(PaymentCollectionPhase::Settling, $process->state()->phase);
        self::assertFalse($process->isComplete());

        self::recorded($process, '100.00', 'evt-recorded');
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_allocates_nothing_for_a_confirmation_the_gateway_has_already_reported(): void
    {
        $process = self::submitted();
        self::confirm($process);
        self::recorded($process, '100.00', 'evt-recorded');

        self::confirm($process);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue(
            $process->state()->collected->expect('the collection has landed')->isEqualTo(Money::of('100.00', 'GBP')),
        );
    }

    #[Test]
    public function it_moves_no_money_when_the_facts_answer_a_different_bound(): void
    {
        $process = self::submitted();

        $process->handle(self::deliver(
            self::confirmed(),
            'evt-confirmed',
            ProcessFacts::forRequest(
                FactRequest::allocatedBy('captured_payment:payment-1', OrderId::fromString(self::ORDER)),
                self::target(),
            ),
        ));

        self::assertSame([], $process->reaction()->commands());
        self::assertCount(1, $process->reaction()->notifications());
        self::assertTrue($process->state()->collected->isNone());
    }

    #[Test]
    public function a_confirmation_the_read_side_cannot_place_is_raised_rather_than_dropped(): void
    {
        $process = self::submitted();
        $confirmedAt = Instant::of(self::SUBMITTED_AT + 86_400);

        $process->handle(self::deliver(self::confirmed(), 'evt-confirmed', recordedAt: $confirmedAt));

        self::assertSame([], $process->reaction()->commands());
        self::assertSame([], $process->reaction()->deadlines());
        self::assertEquals(
            [
                new CollectionUnallocated(
                    PaymentId::fromString(self::PAYMENT),
                    OrderId::fromString(self::ORDER),
                    Money::of('100.00', 'GBP'),
                    $confirmedAt,
                ),
            ],
            $process->reaction()->notifications(),
        );
        // Still collecting, so a redelivery the read side can answer is still allocated.
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
        self::assertTrue($process->state()->collected->isNone());

        self::confirm($process);

        self::assertCount(1, $process->reaction()->commands());
        self::assertSame([], $process->reaction()->notifications());
    }

    #[Test]
    public function it_asks_for_another_way_to_pay_when_the_scheme_rejects_the_collection(): void
    {
        $process = self::submitted();
        $armed = self::armedDeadline($process);

        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $hook = $notifications[0];
        self::assertInstanceOf(FallbackPaymentMethodRequested::class, $hook);
        self::assertSame(self::ORDER, $hook->order->value);
        self::assertTrue($hook->amountDue->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($hook->requestedAt->isEqualTo(Instant::of(self::SUBMITTED_AT)));

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertTrue($cancelled[0]->id()->equals($armed));

        // Nothing was ever collected, so there is nothing to compensate and nothing to await.
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_reverses_nothing_on_a_failure_because_no_money_had_moved(): void
    {
        $process = self::submitted();
        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        self::assertSame([], $process->reaction()->commands());
    }

    #[Test]
    public function it_allocates_nothing_for_a_confirmation_arriving_after_the_scheme_failed_it(): void
    {
        // The flow is closed and nothing was collected: a late confirmation webhook is not money this
        // saga may still allocate, whatever its gateway event id.
        $process = self::submitted();
        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        self::confirm($process);

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_allocates_nothing_for_a_confirmation_recorded_against_a_different_payment(): void
    {
        $process = self::submitted();

        $process->handle(Delivery::of(
            self::TYPE,
            self::confirmed(),
            'evt-confirmed',
            PaymentId::fromString('payment-2'),
            self::PAYMENT,
            self::outstanding(),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
    }

    #[Test]
    public function a_process_resumed_from_its_stored_state_carries_on_where_it_left_off(): void
    {
        // The runner rebuilds the saga from the state store between messages. A resumed process that
        // started afresh would have forgotten the submission and would allocate nothing.
        $resumed = new DirectDebitCollectionProcess(Duration::ofDays(5), self::submitted()->state());

        self::confirm($resumed);

        self::assertCount(1, $resumed->reaction()->commands());
    }

    #[Test]
    public function it_ignores_a_failure_arriving_after_the_flow_closed(): void
    {
        $process = self::submitted();
        self::confirm($process);

        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_escalates_an_overdue_confirmation_without_concluding_it_failed(): void
    {
        $process = self::submitted();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::SUBMITTED_AT)->plus(Duration::ofDays(5));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $alert = $notifications[0];
        self::assertInstanceOf(DirectDebitConfirmationOverdue::class, $alert);
        self::assertSame(self::PAYMENT, $alert->payment->value);
        self::assertSame(self::ORDER, $alert->order->value);
        self::assertTrue($alert->amount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($alert->expectedBy->isEqualTo($firedAt));

        // No verdict: no command, and the flow stays open for a late answer.
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
        self::assertTrue($process->state()->deadline->isNone());
    }

    #[Test]
    public function it_still_allocates_a_confirmation_that_arrives_after_the_window_elapsed(): void
    {
        $process = self::submitted();
        $armed = self::armedDeadline($process);
        $process->handle(self::deliver(new DeadlineFired($armed, Instant::of(self::SUBMITTED_AT + 500)), 'evt-fired'));

        self::confirm($process);

        // The whole point of not closing on the window: money that arrives late still lands.
        self::assertCount(1, $process->reaction()->commands());
        self::recorded($process, '100.00', 'evt-recorded');
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_escalates_nothing_for_a_deadline_it_no_longer_holds(): void
    {
        $process = self::submitted();

        $process->handle(self::deliver(
            new DeadlineFired(DeadlineId::fromString('some-other-window'), Instant::of(self::SUBMITTED_AT + 500)),
            'evt-fired',
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_escalates_only_once_for_a_redelivered_firing(): void
    {
        $process = self::submitted();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::SUBMITTED_AT + 500);
        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired-again'));

        // The window was released when it fired, so a duplicate firing matches nothing.
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_an_unrelated_payload(): void
    {
        $process = self::submitted();
        $process->handle(self::deliver(new stdClass(), 'evt-noise'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_counts_a_redelivered_allocation_fact_only_once(): void
    {
        $process = self::submitted();
        self::confirm($process);
        self::recorded($process, '60.00', 'evt-recorded');

        self::recorded($process, '60.00', 'evt-recorded');

        self::assertTrue($process->state()->recorded(Money::zero('GBP'))->isEqualTo(Money::of('60.00', 'GBP')));
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_routes_a_payment_fact_to_that_payment_and_a_shared_fact_to_the_whole_workflow(): void
    {
        self::assertSame(
            ProcessRouteKind::Scoped,
            DirectDebitCollectionProcess::route(self::deliver(self::confirmed(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            DirectDebitCollectionProcess::route(self::onAllocation(
                new AllocationRecorded(
                    CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                    Money::of('100.00', 'GBP'),
                    ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
                ),
                'evt-r',
            )->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::None,
            DirectDebitCollectionProcess::route(self::deliver(new stdClass(), 'evt-r')->message)->kind,
        );
    }

    #[Test]
    public function it_correlates_every_subscribed_event_on_the_correlation_header(): void
    {
        $correlated = DirectDebitCollectionProcess::correlateBy();

        self::assertSame(
            [
                PaymentInitiated::class,
                PaymentSubmitted::class,
                PaymentConfirmed::class,
                PaymentFailed::class,
                AllocationRecorded::class,
                AllocationOverpaymentDetected::class,
                DeadlineFired::class,
            ],
            Vec\keys($correlated),
        );

        foreach ($correlated as $header) {
            self::assertSame(MessageHeaders::CORRELATION_ID, $header);
        }
    }

    #[Test]
    public function it_is_stored_under_a_stable_process_type(): void
    {
        self::assertSame('direct_debit_collection', DirectDebitCollectionProcess::type()->value);
    }

    #[Test]
    public function it_rejects_a_non_positive_confirmation_window(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A confirmation window must be strictly positive.');

        new DirectDebitCollectionProcess(Duration::zero());
    }

    #[Test]
    public function it_refuses_to_report_a_decision_before_it_has_handled_anything(): void
    {
        $this->expectException(LogicException::class);

        new DirectDebitCollectionProcess(Duration::ofDays(5))->reaction();
    }

    private static function process(): DirectDebitCollectionProcess
    {
        return new DirectDebitCollectionProcess(Duration::ofDays(5));
    }

    /** A collection that has been submitted to the scheme, under its confirmation window. */
    private static function submitted(): DirectDebitCollectionProcess
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));
        $process->handle(self::deliver(new PaymentSubmitted(self::reference()), 'evt-submitted'));

        return $process;
    }

    private static function confirm(DirectDebitCollectionProcess $process): void
    {
        $process->handle(self::deliver(self::confirmed(), 'evt-confirmed', self::outstanding()));
    }

    private static function recorded(DirectDebitCollectionProcess $process, string $amount, string $eventId): void
    {
        $process->handle(self::onAllocation(
            new AllocationRecorded(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of($amount, 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            $eventId,
        ));
    }

    private static function armedDeadline(DirectDebitCollectionProcess $process): DeadlineId
    {
        return $process->state()->deadline->expect('a submitted collection holds its confirmation window');
    }

    private static function deliver(
        object $payload,
        string $eventId,
        ?ProcessFacts $facts = null,
        ?Instant $recordedAt = null,
    ): ProcessInput {
        return Delivery::of(
            self::TYPE,
            $payload,
            $eventId,
            PaymentId::fromString(self::PAYMENT),
            self::PAYMENT,
            $facts,
            recordedAt: $recordedAt,
        );
    }

    private static function onAllocation(object $payload, string $eventId): ProcessInput
    {
        return Delivery::of(
            self::TYPE,
            $payload,
            $eventId,
            AllocationId::fromString('alloc-' . self::ORDER),
            self::PAYMENT,
        );
    }

    private static function initiated(
        MethodFamily $family = MethodFamily::Mandate,
        ?string $order = self::ORDER,
    ): PaymentInitiated {
        return new PaymentInitiated(
            $family,
            Money::of('100.00', 'GBP'),
            Provider::fromString('gocardless'),
            $order === null ? None() : Some(OrderId::fromString($order)),
            None(),
        );
    }

    private static function confirmed(string $amount = '100.00'): PaymentConfirmed
    {
        return new PaymentConfirmed(
            Money::of($amount, 'GBP'),
            self::reference(),
            'gw-confirmation-1',
            Instant::of(self::SUBMITTED_AT + 86_400),
        );
    }

    private static function failure(): PaymentFailed
    {
        return new PaymentFailed(
            new GatewayError(
                Provider::fromString('gocardless'),
                'mandate_cancelled',
                'The mandate was cancelled.',
                false,
                None(),
            ),
            'gw-failure-1',
        );
    }

    private static function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('gocardless'), 'collection', 'pm_1');
    }

    private static function target(): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString('alloc-' . self::ORDER),
            OrderId::fromString(self::ORDER),
            Money::of('100.00', 'GBP'),
        );
    }

    private static function outstanding(): ProcessFacts
    {
        return ProcessFacts::forRequest(FactRequest::outstanding(OrderId::fromString(self::ORDER)), self::target());
    }
}
