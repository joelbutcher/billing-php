<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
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
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Payments\Command\ExpireAuthorization;
use JoelButcher\Billing\Core\Payments\Command\VoidAuthorization;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;
use JoelButcher\Billing\Core\Process\AuthCaptureProcess;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Core\Process\PaymentCollectionAccounting;
use JoelButcher\Billing\Core\Process\PaymentCollectionRouting;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(AuthCaptureProcess::class)]
#[CoversClass(PaymentCollectionState::class)]
#[CoversClass(PaymentCollectionPhase::class)]
#[CoversClass(CapturedPaymentSource::class)]
#[CoversClass(PaymentCollectionAccounting::class)]
#[CoversClass(PaymentCollectionRouting::class)]
final class AuthCaptureProcessTest extends TestCase
{
    private const int AUTHORIZED_AT = Delivery::DEFAULT_RECORDED_AT;

    private const string TYPE = 'auth_capture';

    private const string PAYMENT = 'payment-1';

    private const string ORDER = 'order-1';

    #[Test]
    public function it_arms_an_authorization_expiry_deadline_measured_from_the_envelope(): void
    {
        $process = self::authorized();

        $deadlines = $process->reaction()->deadlines();

        self::assertCount(1, $deadlines);
        $scheduled = $deadlines[0];
        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::AUTHORIZED_AT)->plus(Duration::ofDays(7))));
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_narrows_the_expectation_to_what_the_gateway_actually_authorized(): void
    {
        $process = self::started();
        $process->handle(self::deliver(self::authorization('60.00'), 'evt-authorized'));

        self::assertTrue(
            $process
                ->state()
                ->expected
                ->expect('an authorized process knows what it may collect')
                ->isEqualTo(Money::of('60.00', 'GBP')),
        );

        // A gateway that authorized less than was asked must still be able to complete: a
        // 60.00 capture against a 100.00 expectation would otherwise never close inbound.
        self::capture($process, '60.00', 'gw-capture-1');

        self::assertTrue($process->state()->isFullyCollected());
    }

    #[Test]
    public function it_does_not_re_arm_the_window_when_the_authorization_is_redelivered(): void
    {
        $process = self::authorized();

        $process->handle(self::deliver(
            self::authorization(),
            'evt-authorized',
            recordedAt: Instant::of(self::AUTHORIZED_AT + 3_600),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_payment_that_is_not_an_auth_capture_payment(): void
    {
        $process = new AuthCaptureProcess(Duration::ofDays(7));
        $process->handle(self::deliver(self::initiated(family: MethodFamily::Instant), 'evt-initiated'));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_ignores_a_payment_that_funds_no_order(): void
    {
        $process = new AuthCaptureProcess(Duration::ofDays(7));
        $process->handle(self::deliver(self::initiated(order: null), 'evt-initiated'));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_ignores_a_payment_fact_addressed_to_a_different_payment(): void
    {
        $process = new AuthCaptureProcess(Duration::ofDays(7));

        // Scope says this process is payment-1; the stream says payment-2.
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
    public function it_does_not_authorize_a_process_that_never_saw_its_payment(): void
    {
        $process = new AuthCaptureProcess(Duration::ofDays(7));
        $process->handle(self::deliver(self::authorization(), 'evt-authorized'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->authorization->isNone());
    }

    #[Test]
    public function it_allocates_a_capture_as_an_ordinary_captured_payment(): void
    {
        $process = self::authorized();
        self::capture($process, '100.00', 'gw-capture-1');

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
    public function it_asks_the_outstanding_bound_for_a_capture_and_nothing_otherwise(): void
    {
        $process = self::authorized();

        $request = $process
            ->requires(self::deliver(self::captured(), 'evt-captured')->message)
            ->expect('a capture always asks for a bound');

        self::assertSame(FactKind::Outstanding, $request->kind);
        self::assertTrue($request->fundingSource->isNone());
        self::assertTrue($process->requires(self::deliver(self::authorization(), 'evt-authorized')->message)->isNone());
    }

    #[Test]
    public function it_stands_the_window_down_once_the_authorization_is_fully_drawn(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);

        self::capture($process, '100.00', 'gw-capture-1');

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertInstanceOf(CancelDeadline::class, $cancelled[0]);
        self::assertTrue($cancelled[0]->id()->equals($armed));

        // Closed, but NOT finished: Allocation has yet to say what it did with the capture.
        self::assertSame(PaymentCollectionPhase::Settling, $process->state()->phase);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_keeps_the_window_armed_after_a_partial_capture(): void
    {
        $process = self::authorized();
        self::capture($process, '40.00', 'gw-capture-1');

        self::assertSame([], $process->reaction()->deadlines());
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
        self::assertFalse($process->state()->isFullyCollected());
    }

    #[Test]
    public function it_accumulates_two_partial_captures_into_one_expectation(): void
    {
        $process = self::authorized();
        self::capture($process, '40.00', 'gw-capture-1');
        self::capture($process, '60.00', 'gw-capture-2');

        self::assertTrue(
            $process->state()->collected->expect('two captures have landed')->isEqualTo(Money::of('100.00', 'GBP')),
        );

        // Two indistinguishable facts on one stream: they are accounted against the total, so
        // the process finishes only when BOTH have landed.
        self::recorded($process, '40.00', 'evt-recorded-1');
        self::assertFalse($process->isComplete());

        self::recorded($process, '60.00', 'evt-recorded-2');
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_offers_nothing_for_a_capture_the_gateway_has_already_reported(): void
    {
        $process = self::authorized();
        self::capture($process, '40.00', 'gw-capture-1');

        self::capture($process, '40.00', 'gw-capture-1');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue(
            $process->state()->collected->expect('one capture has landed')->isEqualTo(Money::of('40.00', 'GBP')),
        );
    }

    #[Test]
    public function it_moves_no_money_when_the_facts_answer_a_different_bound(): void
    {
        $process = self::authorized();

        $process->handle(self::deliver(
            self::captured(),
            'evt-captured',
            ProcessFacts::forRequest(
                FactRequest::allocatedBy('captured_payment:payment-1', OrderId::fromString(self::ORDER)),
                self::target('100.00'),
            ),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->collected->isNone());
    }

    #[Test]
    public function it_moves_no_money_when_the_facts_do_not_cover_the_order(): void
    {
        $process = self::authorized();

        $process->handle(self::deliver(
            self::captured(),
            'evt-captured',
            ProcessFacts::forRequest(FactRequest::outstanding(OrderId::fromString(self::ORDER))),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_an_allocation_fact_naming_a_different_funding_source(): void
    {
        $process = self::collecting();

        $process->handle(self::onAllocation(
            new AllocationRecorded(
                FundingSourceRef::lenderAdvance('agreement-1'),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-recorded',
        ));

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_ignores_an_allocation_fact_recorded_on_a_different_stream(): void
    {
        $process = self::collecting();

        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-recorded',
            AllocationId::fromString('alloc-other'),
            self::PAYMENT,
        ));

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_counts_a_redelivered_allocation_fact_only_once(): void
    {
        $process = self::collecting();
        self::recorded($process, '60.00', 'evt-recorded');

        self::recorded($process, '60.00', 'evt-recorded');

        // 60 of a 100 offer is accounted for; double-counting would reach 120 and, with a
        // >= test, would have settled the collection on money that never landed.
        self::assertTrue($process->state()->recorded(Money::zero('GBP'))->isEqualTo(Money::of('60.00', 'GBP')));
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_completes_when_a_capped_capture_is_explained_by_a_spill(): void
    {
        $process = self::collecting();
        self::recorded($process, '60.00', 'evt-recorded');

        $process->handle(self::onAllocation(
            new AllocationOverpaymentDetected(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('40.00', 'GBP'),
            ),
            'evt-spilled',
        ));

        self::assertTrue($process->state()->spilled(Money::zero('GBP'))->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_ignores_an_unrelated_payload(): void
    {
        $process = self::collecting();
        $process->handle(self::deliver(new stdClass(), 'evt-noise'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_expires_an_authorization_nothing_was_captured_under(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);

        $process->handle(self::deliver(new DeadlineFired($armed, Instant::of(self::AUTHORIZED_AT + 100)), 'evt-fired'));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(ExpireAuthorization::class, $command);
        self::assertTrue($command->expiredAt->isEqualTo(Instant::of(self::AUTHORIZED_AT + 100)));
        self::assertSame(self::PAYMENT, $commands[0]->target->toString());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_expires_nothing_for_a_deadline_it_no_longer_holds(): void
    {
        $process = self::authorized();

        $process->handle(self::deliver(
            new DeadlineFired(DeadlineId::fromString('some-other-deadline'), Instant::of(self::AUTHORIZED_AT + 100)),
            'evt-fired',
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_commands_no_expiry_once_something_has_been_captured(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);
        self::capture($process, '40.00', 'gw-capture-1');

        $process->handle(self::deliver(new DeadlineFired($armed, Instant::of(self::AUTHORIZED_AT + 100)), 'evt-fired'));

        // A partially-captured authorization has left `Authorized` for good, so `ExpireAuthorization`
        // would be rejected; the uncaptured remainder simply lapses at the gateway.
        self::assertSame([], $process->reaction()->commands());
        // And it stays OPEN: the lifecycle still permits a further capture.
        self::assertSame(PaymentCollectionPhase::Collecting, $process->state()->phase);
        self::assertTrue($process->state()->deadline->isNone());
    }

    #[Test]
    public function it_still_allocates_a_capture_that_arrives_after_the_window_elapsed(): void
    {
        // The lifecycle permits `Captured → Captured`, so a delayed second slice is a real event.
        // Closing the flow when the window fired would silently drop this money.
        $process = self::authorized();
        $armed = self::armedDeadline($process);
        self::capture($process, '40.00', 'gw-capture-1');
        $process->handle(self::deliver(new DeadlineFired($armed, Instant::of(self::AUTHORIZED_AT + 100)), 'evt-fired'));

        self::capture($process, '60.00', 'gw-capture-2');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertTrue($command->offered->isEqualTo(Money::of('60.00', 'GBP')));

        // Fully drawn now, so inbound closes — and there is no window left to cancel.
        self::assertSame(PaymentCollectionPhase::Settling, $process->state()->phase);
        self::assertSame([], $process->reaction()->deadlines());

        self::recorded($process, '40.00', 'evt-recorded-1');
        self::recorded($process, '60.00', 'evt-recorded-2');
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_expires_nothing_twice_when_the_window_firing_is_redelivered(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::AUTHORIZED_AT + 100);
        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired-again'));

        // The window was released when it fired, so the duplicate matches nothing.
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_voids_a_held_authorization_when_the_order_is_cancelled(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);

        $process->handle(self::onOrder(new OrderCancelled(), 'evt-cancelled'));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(VoidAuthorization::class, $command);
        self::assertSame('auth_1', $command->authorization->id);
        self::assertSame(self::PAYMENT, $commands[0]->target->toString());

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertTrue($cancelled[0]->id()->equals($armed));
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_voids_nothing_when_another_order_is_cancelled(): void
    {
        $process = self::authorized();

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderCancelled(),
            'evt-cancelled',
            OrderId::fromString('order-2'),
            self::PAYMENT,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_voids_nothing_once_money_has_been_captured(): void
    {
        $process = self::authorized();
        self::capture($process, '40.00', 'gw-capture-1');

        $process->handle(self::onOrder(new OrderCancelled(), 'evt-cancelled'));

        // Money already taken is undone by a refund, never by a void.
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(PaymentCollectionPhase::Settling, $process->state()->phase);
    }

    #[Test]
    public function it_voids_nothing_for_an_order_cancellation_recorded_on_the_wrong_stream(): void
    {
        $process = self::authorized();
        $process->handle(self::deliver(new OrderCancelled(), 'evt-cancelled'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_closes_on_a_void_and_stands_the_window_down(): void
    {
        $process = self::authorized();
        $armed = self::armedDeadline($process);

        $process->handle(self::deliver(new PaymentVoided(self::reference()), 'evt-voided'));

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertTrue($cancelled[0]->id()->equals($armed));
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_closes_nothing_on_a_void_recorded_against_a_different_payment(): void
    {
        // Broadcast fan-out and redelivery both make this a real delivery. Standing this payment's
        // window down for another payment's void would leave a live authorization untimed.
        $process = self::authorized();

        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentVoided(self::reference()),
            'evt-voided',
            PaymentId::fromString('payment-2'),
            self::PAYMENT,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
        self::assertTrue($process->state()->deadline->isSome());
    }

    #[Test]
    public function it_voids_nothing_for_an_order_cancelled_before_its_payment_was_seen(): void
    {
        // Dispatch is unordered: the cancellation can reach a process that has no order to compare
        // it with yet. It must be ignored, not taken as ours.
        $process = self::process();

        $process->handle(self::onOrder(new OrderCancelled(), 'evt-cancelled'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function a_process_resumed_from_its_stored_state_carries_on_where_it_left_off(): void
    {
        // The runner rebuilds the saga from the state store between messages. A resumed process that
        // started afresh would have forgotten the authorization and would allocate nothing.
        $resumed = new AuthCaptureProcess(Duration::ofDays(7), self::authorized()->state());

        self::capture($resumed, '100.00', 'gw-capture-1');

        self::assertCount(1, $resumed->reaction()->commands());
        self::assertTrue($resumed->state()->isFullyCollected());
    }

    #[Test]
    public function it_closes_on_an_expired_authorization(): void
    {
        $process = self::authorized();
        $process->handle(self::deliver(
            new PaymentAuthorizationExpired(Instant::of(self::AUTHORIZED_AT + 100)),
            'evt-expired',
        ));

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function it_closes_on_a_failure_before_any_authorization(): void
    {
        $process = self::started();
        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        self::assertTrue($process->isComplete());
        self::assertInstanceOf(FallbackPaymentMethodRequested::class, $process->reaction()->notifications()[0] ?? null);
    }

    #[Test]
    public function it_asks_for_another_way_to_pay_only_once_when_a_decline_is_redelivered(): void
    {
        $process = self::started();
        $process->handle(self::deliver(self::failure(), 'evt-failed'));

        $process->handle(self::deliver(self::failure(), 'evt-failed-again'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_asks_for_another_way_to_pay_when_the_authorization_expires(): void
    {
        $process = self::started();

        $process->handle(self::deliver(
            new PaymentAuthorizationExpired(Instant::of(self::AUTHORIZED_AT + 100)),
            'evt-expired',
        ));

        self::assertInstanceOf(FallbackPaymentMethodRequested::class, $process->reaction()->notifications()[0] ?? null);
    }

    #[Test]
    public function it_ignores_a_terminal_fact_once_already_closed(): void
    {
        $process = self::authorized();
        $process->handle(self::deliver(new PaymentVoided(self::reference()), 'evt-voided'));

        $process->handle(self::deliver(new PaymentVoided(self::reference()), 'evt-voided-again'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_offers_nothing_for_a_capture_arriving_after_the_flow_closed(): void
    {
        $process = self::authorized();
        $process->handle(self::deliver(new PaymentVoided(self::reference()), 'evt-voided'));

        self::capture($process, '100.00', 'gw-capture-late');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_routes_a_payment_fact_to_that_payment_and_a_shared_fact_to_the_whole_workflow(): void
    {
        self::assertSame(
            ProcessRouteKind::Scoped,
            AuthCaptureProcess::route(self::message(self::captured(), PaymentId::fromString(self::PAYMENT)))->kind,
        );
        self::assertSame(
            [self::PAYMENT],
            AuthCaptureProcess::route(self::message(self::captured(), PaymentId::fromString(self::PAYMENT)))->scopes,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            AuthCaptureProcess::route(self::message(new OrderCancelled(), OrderId::fromString(self::ORDER)))->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            AuthCaptureProcess::route(self::message(
                new DeadlineFired(DeadlineId::fromString('d'), Instant::of(self::AUTHORIZED_AT)),
                null,
            ))->kind,
        );
    }

    #[Test]
    public function it_routes_nothing_it_does_not_subscribe_to(): void
    {
        self::assertSame(ProcessRouteKind::None, AuthCaptureProcess::route(self::message(new stdClass(), null))->kind);
    }

    #[Test]
    public function it_routes_a_payment_fact_recorded_on_a_foreign_stream_nowhere(): void
    {
        // Broadcasting it would hand one payment's capture to every payment in the workflow.
        self::assertSame(
            ProcessRouteKind::None,
            AuthCaptureProcess::route(self::message(self::captured(), OrderId::fromString(self::ORDER)))->kind,
        );
    }

    #[Test]
    public function it_correlates_every_subscribed_event_on_the_correlation_header(): void
    {
        $correlated = AuthCaptureProcess::correlateBy();

        self::assertSame(
            [
                PaymentInitiated::class,
                PaymentAuthorized::class,
                PaymentCaptured::class,
                PaymentVoided::class,
                PaymentAuthorizationExpired::class,
                PaymentFailed::class,
                OrderCancelled::class,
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
        self::assertSame('auth_capture', AuthCaptureProcess::type()->value);
    }

    #[Test]
    public function it_rejects_a_non_positive_authorization_window(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization window must be strictly positive.');

        new AuthCaptureProcess(Duration::zero());
    }

    #[Test]
    public function it_refuses_to_report_a_decision_before_it_has_handled_anything(): void
    {
        $this->expectException(LogicException::class);

        new AuthCaptureProcess(Duration::ofDays(7))->reaction();
    }

    #[Test]
    public function accounting_against_a_collection_that_offered_nothing_changes_nothing(): void
    {
        // A stream can only account for an offer that was made, so this is the shape of a fact
        // arriving for a collection that has commanded nothing: it must leave the state alone
        // rather than settle a movement that does not exist.
        $fresh = PaymentCollectionState::fresh();

        $accounted = $fresh->account(static fn(PendingMovement $movement): PendingMovement => $movement->record(
            EventId::fromString('evt-recorded'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            Money::of('100.00', 'GBP'),
        ));

        self::assertSame($fresh->phase, $accounted->phase);
        self::assertTrue($accounted->movement->isNone());
        self::assertTrue($accounted->isAccounted());
        self::assertTrue($accounted->recorded(Money::zero('GBP'))->isZero());
        self::assertTrue($accounted->spilled(Money::zero('GBP'))->isZero());
    }

    private static function process(): AuthCaptureProcess
    {
        return new AuthCaptureProcess(Duration::ofDays(7));
    }

    /** A process that has seen its payment initiated. */
    private static function started(): AuthCaptureProcess
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));

        return $process;
    }

    /** A process holding a live authorization and its expiry window. */
    private static function authorized(): AuthCaptureProcess
    {
        $process = self::started();
        $process->handle(self::deliver(self::authorization(), 'evt-authorized'));

        return $process;
    }

    /** A process that has captured the whole authorization and is awaiting its accounting. */
    private static function collecting(): AuthCaptureProcess
    {
        $process = self::authorized();
        self::capture($process, '100.00', 'gw-capture-1');

        return $process;
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function capture(AuthCaptureProcess $process, string $amount, string $gatewayEventId): void
    {
        $process->handle(self::deliver(
            self::captured($amount, $gatewayEventId),
            "evt-captured-{$gatewayEventId}",
            self::outstanding('100.00'),
        ));
    }

    private static function recorded(AuthCaptureProcess $process, string $amount, string $eventId): void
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

    private static function armedDeadline(AuthCaptureProcess $process): DeadlineId
    {
        return $process->state()->deadline->expect('an authorized process holds its expiry window');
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

    /** A fact recorded on the Allocation stream this process commanded. */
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

    /** A fact recorded on the order this payment funds. */
    private static function onOrder(object $payload, string $eventId): ProcessInput
    {
        return Delivery::of(self::TYPE, $payload, $eventId, OrderId::fromString(self::ORDER), self::PAYMENT);
    }

    private static function message(object $payload, PaymentId|OrderId|null $stream): Message
    {
        return self::deliver($payload, 'evt-routing')->message->withHeader(Header::AGGREGATE_ROOT_ID, $stream);
    }

    private static function initiated(
        string $amount = '100.00',
        MethodFamily $family = MethodFamily::AuthCapture,
        ?string $order = self::ORDER,
    ): PaymentInitiated {
        return new PaymentInitiated(
            $family,
            Money::of($amount, 'GBP'),
            Provider::fromString('stripe'),
            $order === null ? None() : Some(OrderId::fromString($order)),
            None(),
        );
    }

    private static function authorization(string $amount = '100.00'): PaymentAuthorized
    {
        return new PaymentAuthorized(
            Money::of($amount, 'GBP'),
            AuthorizationTerms::survivingPartialCapture(Money::of($amount, 'GBP')),
            self::reference(),
        );
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function captured(
        string $amount = '100.00',
        string $gatewayEventId = 'gw-capture-1',
    ): PaymentCaptured {
        return new PaymentCaptured(
            Money::of($amount, 'GBP'),
            self::reference(),
            $gatewayEventId,
            Instant::of(self::AUTHORIZED_AT + 60),
        );
    }

    private static function failure(): PaymentFailed
    {
        return new PaymentFailed(
            new GatewayError(Provider::fromString('stripe'), 'card_declined', 'The card was declined.', false, None()),
            'gw-failure-1',
        );
    }

    private static function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');
    }

    private static function target(string $amount): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString('alloc-' . self::ORDER),
            OrderId::fromString(self::ORDER),
            Money::of($amount, 'GBP'),
        );
    }

    private static function outstanding(string $amount): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::outstanding(OrderId::fromString(self::ORDER)),
            self::target($amount),
        );
    }
}
