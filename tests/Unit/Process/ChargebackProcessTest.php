<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\RefundOutcome;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\ChargebackProcess;
use JoelButcher\Billing\Core\Process\Notification\ChargebackEvidenceDue;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\PaymentDisputeClosed;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(ChargebackProcess::class)]
#[CoversClass(PaymentCompensationState::class)]
#[CoversClass(PaymentCompensationPhase::class)]
#[CoversClass(PaymentChargedBack::class)]
#[CoversClass(ChargebackEvidenceDue::class)]
#[CoversClass(PaymentDisputeClosed::class)]
final class ChargebackProcessTest extends TestCase
{
    private const int DISPUTED_AT = Delivery::DEFAULT_RECORDED_AT + 86_400;

    private const string TYPE = 'chargeback';

    private const string PAYMENT = 'payment-1';

    private const string ORDER = 'order-1';

    /** The causation the saga stamps on the reversal it issues from `evt-disputed`. */
    private const string REVERSAL_CAUSATION = 'evt-disputed#chargeback-reversal';

    /** The same, for the second episode's dispute. */
    private const string SECOND_REVERSAL_CAUSATION = 'evt-disputed-2#chargeback-reversal';

    #[Test]
    public function it_reverses_what_the_payment_allocated_when_a_scheme_takes_it_back(): void
    {
        $process = self::disputed('100.00', '100.00');

        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(ReverseAllocation::class, $command);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(FundingSourceKind::CapturedPayment, $command->source->kind);
        self::assertSame(self::PAYMENT, $command->source->reference);
        self::assertTrue($command->amount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->obligation->equals(ObligationRef::forOrder(OrderId::fromString(self::ORDER))));
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);
    }

    #[Test]
    public function it_asks_what_this_payment_allocated_and_never_the_obligations_total(): void
    {
        $process = self::watching();

        $request = $process
            ->requires(self::deliver(self::dispute(), 'evt-disputed')->message)
            ->expect('a dispute always asks for a bound');

        // The per-source bound: the obligation's net would let this card's chargeback reverse a
        // deposit paid by another method entirely.
        self::assertSame(FactKind::AllocatedBySource, $request->kind);
        self::assertSame(
            'captured_payment:payment-1',
            $request->fundingSource->expect('a per-source request names its source'),
        );
    }

    #[Test]
    public function it_asks_for_nothing_on_events_that_move_no_money(): void
    {
        $process = self::watching();

        self::assertTrue(
            $process
                ->requires(self::deliver(
                    new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
                    'evt-r',
                )->message)
                ->isNone(),
        );
    }

    #[Test]
    public function it_asks_for_nothing_before_it_knows_the_payment(): void
    {
        $process = self::process();

        self::assertTrue($process->requires(self::deliver(self::dispute(), 'evt-disputed')->message)->isNone());
    }

    #[Test]
    public function it_reverses_only_what_the_payment_actually_allocated(): void
    {
        // The scheme reclaims 100 but this payment only ever allocated 60 — the rest of the
        // order was funded some other way.
        $process = self::disputed('100.00', '60.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(ReverseAllocation::class, $command);
        self::assertTrue($command->amount->isEqualTo(Money::of('60.00', 'GBP')));
    }

    #[Test]
    public function it_reports_the_shortfall_when_a_scheme_reclaims_more_than_was_allocated(): void
    {
        $process = self::disputed('100.00', '60.00');
        self::acknowledge($process, '60.00', 'evt-reversed');

        $announcement = self::announcement($process);

        self::assertTrue($announcement->disputed->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($announcement->reversed->isEqualTo(Money::of('60.00', 'GBP')));
        self::assertTrue($announcement->shortfall()->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function it_arms_the_evidence_window_from_the_disputes_envelope(): void
    {
        $process = self::disputed('100.00', '100.00');

        $deadlines = $process->reaction()->deadlines();
        self::assertCount(1, $deadlines);
        $scheduled = $deadlines[0];
        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::DISPUTED_AT)->plus(Duration::ofDays(14))));
    }

    #[Test]
    public function it_tells_nobody_until_the_reversal_has_been_acknowledged(): void
    {
        $process = self::disputed('100.00', '100.00');

        self::assertSame([], $process->reaction()->notifications());
        self::assertFalse($process->state()->isReversed());

        self::acknowledge($process, '100.00', 'evt-reversed');

        $announcement = self::announcement($process);
        self::assertSame(self::PAYMENT, $announcement->payment->value);
        self::assertSame([self::ORDER], Vec\map($announcement->orders, static fn(OrderId $o): string => $o->value));
        self::assertTrue($announcement->disputedAt->isEqualTo(Instant::of(self::DISPUTED_AT)));
    }

    #[Test]
    public function it_names_only_the_orders_whose_reversal_actually_landed(): void
    {
        $process = self::disputed('100.00', '100.00');

        self::assertSame([], $process->state()->reversedOrders());
    }

    #[Test]
    public function it_records_a_dispute_against_a_payment_that_allocated_nothing(): void
    {
        $process = self::disputed('100.00', '0.00');

        // Nothing to reverse, so no command — but the dispute is still announced, because money
        // left with no allocation to answer for it.
        self::assertSame([], $process->reaction()->commands());
        $announcement = self::announcement($process);
        self::assertTrue($announcement->reversed->isEqualTo(Money::zero('GBP')));
        self::assertTrue($announcement->shortfall()->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertSame([], $announcement->orders);
    }

    #[Test]
    public function it_does_not_throw_inside_a_consumer_on_a_non_positive_claim(): void
    {
        // A malformed claim must not wedge the process on an event it can never handle.
        $process = self::disputed('0.00', '100.00');

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::announcement($process)->reversed->isEqualTo(Money::zero('GBP')));
    }

    #[Test]
    public function it_commands_no_second_reversal_when_the_dispute_is_redelivered(): void
    {
        $process = self::disputed('100.00', '100.00');

        self::dispute_again($process);

        // A second reversal would take the money out twice; Allocation would happily do it.
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_moves_no_money_when_the_facts_answer_a_different_bound(): void
    {
        $process = self::watching();

        $process->handle(self::deliver(
            self::dispute(),
            'evt-disputed',
            ProcessFacts::forRequest(
                FactRequest::outstanding(OrderId::fromString(self::ORDER)),
                self::target('100.00'),
            ),
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function a_dispute_it_could_not_act_on_is_acted_on_when_redelivered_with_an_answer(): void
    {
        // The facts are fail-closed: an unanswered dispute moves no money, and the runner's retry
        // is how it eventually does. Remembering the unanswered delivery as handled would turn
        // that retry into a duplicate — and the scheme's money would never be reversed at all.
        $process = self::watching();
        $process->handle(self::deliver(self::dispute(), 'evt-disputed'));

        self::assertTrue($process->reaction()->isEmpty(), 'Arrange: nothing could be bounded');

        $process->handle(self::deliver(self::dispute(), 'evt-disputed', self::allocated_facts('100.00')));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertTrue(self::reversalIn($commands[0]->command)->amount->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function it_moves_no_money_before_it_knows_what_the_payment_funded(): void
    {
        $process = self::process();
        $process->handle(self::deliver(self::dispute(), 'evt-disputed', self::allocated_facts('100.00')));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_dispute_addressed_to_a_different_payment(): void
    {
        $process = self::watching();

        $process->handle(Delivery::of(
            self::TYPE,
            self::dispute(),
            'evt-disputed',
            PaymentId::fromString('payment-2'),
            self::PAYMENT,
            self::allocated_facts('100.00'),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_payment_that_funds_no_order(): void
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(order: null), 'evt-initiated'));

        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_ignores_an_initiation_recorded_on_another_payments_stream(): void
    {
        // The scope says which payment this instance is for; a payment fact from any other stream
        // is somebody else's, and watching it would bound this payment's chargeback by its order.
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
    public function it_acknowledges_nothing_for_a_reversal_of_a_different_amount(): void
    {
        $process = self::disputed('100.00', '100.00');

        self::acknowledge($process, '40.00', 'evt-reversed');

        // A refund-driven reversal on the same stream, from the same source, must not tick off
        // a chargeback command it has nothing to do with.
        self::assertFalse($process->state()->isReversed());

        // Nor may it count towards the real one: the movement settles only on the EXACT reversal it
        // commanded, and folding the mismatch in would leave it 40.00 over for ever.
        self::acknowledge($process, '100.00', 'evt-reversed-exact');

        self::assertTrue($process->state()->isReversed());
        self::assertTrue(self::announcement($process)->reversed->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_of_this_exact_shape_that_something_else_caused(): void
    {
        // The refund of this same charge, seen from the chargeback's side: same stream, same source,
        // same obligation, same amount. Only the causation says it is not this saga's, and folding
        // it would announce a chargeback that has not landed — then fold the real one too.
        $process = self::disputed('100.00', '100.00');

        self::acknowledge($process, '100.00', 'evt-refund-reversed', 'evt-succeeded#refund-reversal');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_of_another_source_even_carrying_its_causation(): void
    {
        // Recognising the fact as this payment's comes FIRST, and it is not delegated to the
        // causation: a header is wiring, and wiring can be wrong. Money taken back from a finance
        // advance is not this card's money coming out, whatever the envelope claims.
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::onAllocation(
            new AllocationReversed(
                FundingSourceRef::lenderAdvance('advance-1'),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-reversed',
            self::REVERSAL_CAUSATION,
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_against_a_different_obligation(): void
    {
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::onAllocation(
            new AllocationReversed(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('100.00', 'GBP'),
                ObligationRef::forLine(OrderId::fromString(self::ORDER), LineId::fromString('line-1')),
            ),
            'evt-reversed',
        ));

        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_naming_a_different_source(): void
    {
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::onAllocation(
            new AllocationReversed(
                FundingSourceRef::lenderAdvance('advance-1'),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-reversed',
        ));

        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_on_a_different_stream(): void
    {
        $process = self::disputed('100.00', '100.00');

        // Carrying this saga's own causation, so it is the STREAM check alone that refuses it.
        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal('100.00'),
            'evt-reversed',
            AllocationId::fromString('alloc-other'),
            self::PAYMENT,
            causation: self::REVERSAL_CAUSATION,
        ));

        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_acknowledges_nothing_before_a_reversal_was_ever_commanded(): void
    {
        $process = self::watching();

        self::acknowledge($process, '100.00', 'evt-reversed');

        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function allocation_facts_reaching_it_before_it_knows_its_payment_are_ignored(): void
    {
        // Allocation facts broadcast to every instance in the workflow, including one whose own
        // `billing.payment.initiated` has not arrived yet. It has no source to recognise them by, so none of
        // them can be its own.
        $process = self::process();
        $source = CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT));
        $obligation = ObligationRef::forOrder(OrderId::fromString(self::ORDER));

        foreach ([
            new AllocationReversed($source, Money::of('100.00', 'GBP'), $obligation),
            new AllocationRecorded($source, Money::of('100.00', 'GBP'), $obligation),
            new AllocationOverpaymentDetected($source, Money::of('100.00', 'GBP')),
        ] as $index => $fact) {
            $process->handle(self::onAllocation($fact, "evt-allocation-{$index}", self::REVERSAL_CAUSATION));

            self::assertTrue($process->reaction()->isEmpty());
            self::assertFalse($process->state()->isStarted());
        }
    }

    #[Test]
    public function a_second_reversal_its_own_command_caused_announces_nothing_once_it_has_landed(): void
    {
        // Commands are delivered at least once too. A retried reversal that the stream applied again
        // comes back as a NEW fact carrying the same causation — and announcing it would tell the
        // consumer to tear a service down twice for one chargeback.
        $process = self::disputed('100.00', '100.00');
        self::acknowledge($process, '100.00', 'evt-reversed');

        self::acknowledge($process, '100.00', 'evt-reversed-retry');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->isReversed());
    }

    #[Test]
    public function an_allocation_fact_is_never_counted_against_the_reversal(): void
    {
        // A reversal and a re-allocation of this payment are identical in shape, so the phase is what
        // keeps them apart: an allocation fact is folded only while RESTORING. Counting one against the
        // outstanding reversal would report the money gone before it has gone.
        $process = self::disputed('100.00', '100.00');

        self::allocated($process, '100.00', 'evt-allocated', self::REVERSAL_CAUSATION);

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isReversed());

        self::acknowledge($process, '100.00', 'evt-reversed');

        self::assertTrue(self::announcement($process)->reversed->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function a_malformed_causation_header_is_no_causation_rather_than_a_fault(): void
    {
        // Every fact this saga did not cause arrives without its causation, and a header the runner
        // mangled is no different. It folds nothing — and it must not throw inside a consumer.
        $process = self::disputed('100.00', '100.00');
        $delivered = self::onAllocation(self::reversal('100.00'), 'evt-reversed');

        $process->handle(
            new ProcessInput(
                $delivered->process,
                $delivered->message->withHeader(MessageHeaders::CAUSATION_ID, 42),
                $delivered->facts,
            ),
        );

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->isReversed());
    }

    #[Test]
    public function it_announces_a_reversal_exactly_once_under_redelivery(): void
    {
        $process = self::disputed('100.00', '100.00');
        self::acknowledge($process, '100.00', 'evt-reversed');

        self::acknowledge($process, '100.00', 'evt-reversed');

        // The fact is folded by event id, so the duplicate neither double-counts nor announces
        // a second time.
        self::assertSame([], $process->reaction()->notifications());
    }

    #[Test]
    public function it_raises_an_informational_alert_when_the_evidence_window_runs_out(): void
    {
        $process = self::disputed('100.00', '100.00');
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::DISPUTED_AT)->plus(Duration::ofDays(14));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $alert = $notifications[0];
        self::assertInstanceOf(ChargebackEvidenceDue::class, $alert);
        self::assertSame(self::PAYMENT, $alert->payment->value);
        self::assertSame(self::ORDER, $alert->order->value);
        self::assertTrue($alert->dueAt->isEqualTo($firedAt));

        // Informational only: no command, and the dispute is not concluded lost.
        self::assertSame([], $process->reaction()->commands());
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_raises_no_alert_for_a_deadline_it_no_longer_holds(): void
    {
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::deliver(
            new DeadlineFired(DeadlineId::fromString('some-other-window'), Instant::of(self::DISPUTED_AT + 10)),
            'evt-fired',
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_raises_the_evidence_alert_only_once(): void
    {
        $process = self::disputed('100.00', '100.00');
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::DISPUTED_AT + 10);
        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired-again'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_puts_the_money_back_when_the_scheme_resolves_in_the_merchants_favour(): void
    {
        $process = self::disputed('100.00', '100.00');
        $armed = self::armedDeadline($process);
        self::acknowledge($process, '100.00', 'evt-reversed');

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        // A resolution restores the payment to the settled state it was disputed from, so the
        // money is the obligation's again — re-allocated for exactly what was acknowledged.
        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(AllocateFunding::class, $command);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(FundingSourceKind::CapturedPayment, $command->source->kind);
        self::assertTrue($command->offered->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->capacity->funded->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->capacity->alreadyAllocated->isZero());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);

        // The evidence window is irrelevant now, whichever way it was going to go.
        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertInstanceOf(CancelDeadline::class, $cancelled[0]);
        self::assertTrue($cancelled[0]->id()->equals($armed));

        // Nothing is announced until the re-allocation has actually landed.
        self::assertSame([], $process->reaction()->notifications());
    }

    #[Test]
    public function it_leaves_the_money_where_the_scheme_put_it_when_the_dispute_is_lost(): void
    {
        $process = self::disputed('100.00', '100.00');
        $armed = self::armedDeadline($process);
        self::acknowledge($process, '100.00', 'evt-reversed');

        $process->handle(self::deliver(new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-lost-1'), 'evt-lost'));

        // Nothing goes back. A loss is the scheme keeping the money, so commanding a
        // re-allocation here would credit the obligation with funds that never returned.
        self::assertSame([], $process->reaction()->commands());

        // The window is moot either way, so it is still released.
        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertInstanceOf(CancelDeadline::class, $cancelled[0]);
        self::assertTrue($cancelled[0]->id()->equals($armed));

        // The episode is over the moment the loss is known — there is no movement to wait for.
        $closed = self::closure($process);
        self::assertSame(DisputeOutcome::Lost, $closed->outcome);
        self::assertSame('gw-lost-1', $closed->gatewayEventId);
        self::assertSame([self::ORDER], Vec\map($closed->orders, static fn(OrderId $o): string => $o->value));
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function it_waits_for_an_unacknowledged_reversal_before_closing_a_lost_dispute(): void
    {
        // Same race as the won path, and it matters for the same reason: until the stream has
        // accounted for the reversal, the saga cannot say which orders the money left.
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::deliver(new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-lost-1'), 'evt-lost'));

        self::assertSame([], $process->reaction()->commands());
        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        self::acknowledge($process, '100.00', 'evt-reversed');

        // The chargeback announcement and the closure land together, and still no restoration.
        self::assertSame([], $process->reaction()->commands());
        self::assertCount(2, $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function a_won_closure_says_so(): void
    {
        // The counterpart of the lost closure: the outcome is what tells a consumer whether the
        // money came back, and a notification that always meant "won" could not say.
        $process = self::resolved();
        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        self::assertSame(DisputeOutcome::Won, self::closure($process)->outcome);
    }

    #[Test]
    public function a_lost_dispute_does_not_complete_the_saga(): void
    {
        // Tempting, because the payment is terminal — and wrong. Completing tears down the
        // lifetime-wide record of handled messages, which is the only thing stopping a delayed
        // redelivery of this episode's own dispute from opening a phantom one in a fresh saga.
        $process = self::disputed('100.00', '100.00');
        self::acknowledge($process, '100.00', 'evt-reversed');
        $process->handle(self::deliver(new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-lost-1'), 'evt-lost'));

        self::assertFalse($process->isComplete());

        // And the redelivery it guards against really is ignored.
        $process->handle(self::deliver(self::dispute(), 'evt-disputed', self::allocated_facts('100.00')));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_closes_the_episode_only_once_the_re_allocation_is_acknowledged(): void
    {
        $process = self::resolved();

        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        $closed = self::closure($process);
        self::assertSame(self::PAYMENT, $closed->payment->value);
        self::assertSame('gw-resolved-1', $closed->gatewayEventId);
        self::assertSame([self::ORDER], Vec\map($closed->orders, static fn(OrderId $o): string => $o->value));

        // Cleared, not completed: the payment is settled again and can be disputed afresh.
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
        self::assertTrue($process->state()->isStarted());
        self::assertFalse($process->state()->hasResolution());
    }

    #[Test]
    public function it_waits_for_an_unacknowledged_reversal_before_putting_the_money_back(): void
    {
        // The two facts race. Re-allocating first would credit the obligation with money that had
        // not yet left it, and the reversal landing afterwards would leave the order short.
        $process = self::disputed('100.00', '100.00');

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        self::assertSame([], $process->reaction()->commands());
        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        self::acknowledge($process, '100.00', 'evt-reversed');

        // Now the reversal is real, the restoration goes out — in the same reaction as the
        // chargeback announcement, because both became true at once.
        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function it_restores_only_what_the_stream_actually_took_back(): void
    {
        // The scheme reclaimed 100 but only 60 was ever allocated by this payment, so only 60 came
        // out — and only 60 may go back.
        $process = self::disputed('100.00', '60.00');
        self::acknowledge($process, '60.00', 'evt-reversed');

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertTrue(self::allocationIn($commands[0]->command)->offered->isEqualTo(Money::of('60.00', 'GBP')));
    }

    #[Test]
    public function it_closes_at_once_when_a_resolved_dispute_had_taken_nothing_out(): void
    {
        $process = self::disputed('100.00', '0.00');

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        // Nothing came out, so there is nothing to put back and no allocation to command.
        self::assertSame([], $process->reaction()->commands());
        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function it_closes_the_episode_when_a_restoration_can_only_spill(): void
    {
        // The obligation was funded some other way while the dispute ran, so Allocation has
        // nowhere to put the money. Saying so is how the episode concludes instead of hanging.
        $process = self::resolved();

        $process->handle(self::onAllocation(
            new AllocationOverpaymentDetected(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('100.00', 'GBP'),
            ),
            'evt-spilled',
            self::restorationCausation(),
        ));

        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function a_redelivered_original_capture_does_not_acknowledge_the_restoration(): void
    {
        // The sharpest form of the problem: a restoration puts back exactly what the reversal took
        // out, which is exactly what the original capture allocated. So the capture's own
        // `billing.allocation.recorded` — same stream, same source, same obligation, same amount — fits the
        // restoration's expectation perfectly. Only having seen it before tells them apart.
        $process = self::watching();
        self::allocated($process, '100.00', 'evt-captured');

        $process = self::resolvedFrom($process);

        self::allocated($process, '100.00', 'evt-captured');

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function a_concurrent_capture_of_the_same_shape_does_not_close_the_restoration(): void
    {
        // The exploitable case: a capture of this very payment, on the same stream, against the same
        // obligation, for exactly the amount being restored. Nothing in its content distinguishes it
        // from the restoration's own acknowledgement — only what caused it does.
        $process = self::resolved();

        self::allocated($process, '100.00', 'evt-concurrent-capture');

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function unrelated_spills_summing_to_the_offer_do_not_close_the_restoration(): void
    {
        // Worse than a single fact: accumulating spills means any set of unrelated overpayments that
        // happens to add up would have closed the episode on money that never came back.
        $process = self::resolved();

        foreach (['evt-spill-a', 'evt-spill-b'] as $eventId) {
            $process->handle(self::onAllocation(
                new AllocationOverpaymentDetected(
                    CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                    Money::of('50.00', 'GBP'),
                ),
                $eventId,
            ));
        }

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function a_refund_reversal_seen_while_watching_cannot_acknowledge_a_later_chargeback(): void
    {
        // A refund of the same charge reverses the same source against the same obligation, so its
        // fact is first seen while this saga is Watching. Remembering it only if it matched would
        // leave it eligible to be "first delivered" again against an equal chargeback reversal.
        $process = self::watching();
        self::acknowledge($process, '100.00', 'evt-refund-reversal', 'refund-1#refund-reversal');

        $process->handle(self::deliver(
            self::dispute('100.00'),
            'evt-disputed',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT),
        ));
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        self::acknowledge($process, '100.00', 'evt-refund-reversal', 'refund-1#refund-reversal');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);
    }

    #[Test]
    public function it_closes_a_capped_restoration_once_causation_identifies_both_facts(): void
    {
        // With causation the partial case is no longer ambiguous: both facts are provably this saga's,
        // so a restoration Allocation could only part-apply still concludes correctly.
        $process = self::resolved();

        self::allocated($process, '60.00', 'evt-restored-part', self::restorationCausation());
        self::assertSame([], $process->reaction()->notifications());

        $process->handle(self::onAllocation(
            new AllocationOverpaymentDetected(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('40.00', 'GBP'),
            ),
            'evt-restored-spill',
            self::restorationCausation(),
        ));

        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase);

        // The episode is over, so nothing of it may survive into the next one. The causation names
        // a movement that has just been cleared; carrying it forward leaves an identity pointing at
        // nothing, safe today only because the phase test happens to short-circuit first.
        self::assertTrue(
            $process->state()->causation->isNone(),
            'A closed episode must not carry its causation into the next one.',
        );
    }

    #[Test]
    public function it_stalls_rather_than_closing_when_no_causation_is_propagated_at_all(): void
    {
        // The state of the world until the framework adapter carries the header: the re-allocation has
        // been issued and the saga will not conclude on a fact it cannot attribute. A visible stall,
        // never a dispute closed on unattributable money.
        $process = self::resolved();

        self::allocated($process, '100.00', 'evt-restored-no-causation');

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function it_refuses_to_close_on_a_restoration_only_partly_spilled(): void
    {
        // A spill smaller than the offer explains only part of it, so the episode stays open rather
        // than closing on an accounting that does not add up.
        $process = self::resolved();

        $process->handle(self::onAllocation(
            new AllocationOverpaymentDetected(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('40.00', 'GBP'),
            ),
            'evt-restored-spill-part',
            self::restorationCausation(),
        ));

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function episode_one_messages_delivered_during_episode_two_are_ignored(): void
    {
        // Every episode-scoped guard is cleared when an episode ends — that is what makes the saga
        // reusable — so a delayed redelivery from episode 1 fits episode 2 exactly.
        $process = self::resolved();
        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        // Episode 2, deliberately identical in shape to episode 1.
        $process->handle(self::deliver(
            self::dispute('100.00'),
            'evt-disputed-2',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT + 86_400),
        ));
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        // Episode 1's dispute: must not open a third episode or re-command anything.
        $process->handle(self::deliver(
            self::dispute('100.00'),
            'evt-disputed',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT),
        ));
        self::assertTrue($process->reaction()->isEmpty(), 'stale dispute');

        // Episode 1's resolution: must not resolve episode 2 before its reversal has even landed.
        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));
        self::assertTrue($process->reaction()->isEmpty(), 'stale resolution');
        self::assertFalse($process->state()->hasResolution(), 'stale resolution set');

        // Episode 1's reversal acknowledgement: must not acknowledge episode 2's reversal.
        self::acknowledge($process, '100.00', 'evt-reversed');
        self::assertTrue($process->reaction()->isEmpty(), 'stale reversal ack');
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        // Episode 1's restoration: must not acknowledge anything either.
        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());
        self::assertTrue($process->reaction()->isEmpty(), 'stale restoration');

        // Episode 2 still settles on its own, distinct facts.
        self::acknowledge($process, '100.00', 'evt-reversed-2', self::SECOND_REVERSAL_CAUSATION);
        self::assertCount(1, $process->reaction()->notifications());
    }

    #[Test]
    public function a_resolution_that_only_moved_state_is_still_remembered_for_the_next_episode(): void
    {
        // A resolution reaching a dispute whose evidence window has already fired, and whose reversal
        // has not landed yet, cancels nothing and concludes nothing — it changes only what the saga
        // remembers. It is still a message the saga ACTED on, and a delayed redelivery of it must not
        // resolve the next episode before its own scheme decision.
        $process = self::disputed('100.00', '100.00');
        $process->handle(self::deliver(
            new DeadlineFired(self::armedDeadline($process), Instant::of(self::DISPUTED_AT + 10)),
            'evt-fired',
        ));
        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));
        self::assertTrue($process->reaction()->isEmpty(), 'Arrange: the resolution changed only state');

        self::acknowledge($process, '100.00', 'evt-reversed');
        self::allocated($process, '100.00', 'evt-restored', 'evt-reversed#chargeback-restoration');
        self::assertSame(PaymentCompensationPhase::Watching, $process->state()->phase, 'Arrange: episode 1 closed');

        $process->handle(self::deliver(
            self::dispute('100.00'),
            'evt-disputed-2',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT + 86_400),
        ));

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->state()->hasResolution());
    }

    #[Test]
    public function it_handles_a_second_dispute_on_the_same_payment(): void
    {
        $process = self::resolved();
        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        // A settled payment can be disputed again, and the saga must still be there for it.
        $process->handle(self::deliver(
            self::dispute('40.00'),
            'evt-disputed-2',
            self::allocated_facts('40.00'),
            Instant::of(self::DISPUTED_AT + 86_400),
        ));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertTrue(self::reversalIn($commands[0]->command)->amount->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);

        self::acknowledge($process, '40.00', 'evt-reversed-2', self::SECOND_REVERSAL_CAUSATION);

        // The second episode reports its OWN figures, not the first episode's.
        $announcement = self::announcement($process);
        self::assertTrue($announcement->disputed->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertTrue($announcement->reversed->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function it_counts_a_redelivered_restoration_only_once(): void
    {
        $process = self::resolved();
        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        // The episode has already been cleared, so the duplicate matches nothing.
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_an_allocation_fact_while_no_restoration_is_outstanding(): void
    {
        // Only the phase tells a reversal and a restoration apart: they can carry identical
        // amounts, on the same stream, from the same source.
        $process = self::disputed('100.00', '100.00');

        self::allocated($process, '100.00', 'evt-restored', self::restorationCausation());

        self::assertSame(PaymentCompensationPhase::Reversing, $process->state()->phase);
    }

    #[Test]
    public function it_ignores_a_restoration_fact_on_a_different_stream(): void
    {
        $process = self::resolved();

        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-restored',
            AllocationId::fromString('alloc-other'),
            self::PAYMENT,
            causation: self::restorationCausation(),
        ));

        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function it_ignores_a_restoration_fact_naming_a_different_source(): void
    {
        $process = self::resolved();

        $process->handle(self::onAllocation(
            new AllocationRecorded(
                FundingSourceRef::lenderAdvance('advance-1'),
                Money::of('100.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-restored',
            self::restorationCausation(),
        ));

        self::assertSame(PaymentCompensationPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function it_ignores_a_resolution_for_a_dispute_that_never_opened(): void
    {
        $process = self::watching();

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertFalse($process->isComplete());
        self::assertFalse($process->state()->hasResolution(), 'a decision about no open dispute is not kept');

        // Kept, it would decide the NEXT dispute before the scheme had said anything about it: the
        // money would go straight back the moment its reversal landed.
        $process->handle(self::deliver(self::dispute(), 'evt-disputed', self::allocated_facts('100.00')));
        self::acknowledge($process, '100.00', 'evt-reversed');

        self::assertSame([], $process->reaction()->commands());
        self::assertSame(PaymentCompensationPhase::Reversed, $process->state()->phase);
    }

    #[Test]
    public function it_ignores_a_redelivered_resolution(): void
    {
        $process = self::disputed('100.00', '100.00');
        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved-again',
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_resolution_addressed_to_a_different_payment(): void
    {
        $process = self::disputed('100.00', '100.00');

        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
            PaymentId::fromString('payment-2'),
            self::PAYMENT,
        ));

        self::assertFalse($process->state()->hasResolution());
    }

    #[Test]
    public function one_reversal_advances_only_its_causal_owner(): void
    {
        // The symmetric hole, exercised as the runner would: ONE message, routed to every saga that
        // subscribes. A chargeback and a refund on the same payment reverse the same funding source,
        // against the same obligation, on the same stream, for the same amount — so on content alone
        // this single physical movement would acknowledge both and be compensated twice.
        $chargeback = self::disputed('100.00', '100.00');
        $refund = self::pendingRefundOfTheSameCharge();

        $reversal = self::onAllocation(self::reversal('100.00'), 'evt-reversed', self::REVERSAL_CAUSATION);

        $chargeback->handle($reversal);
        $refund->handle($reversal);

        // The chargeback caused it, so the chargeback advances and announces.
        self::assertTrue($chargeback->state()->isReversed());
        self::assertCount(1, $chargeback->reaction()->notifications());

        // The refund did not, so it stays put — and announces nothing.
        self::assertSame(
            RefundOutcome::Reversing,
            $refund->state()->refund(RefundId::fromString('refund-1'))->expect('the refund is followed')->outcome,
        );
        self::assertTrue($refund->reaction()->isEmpty());
    }

    #[Test]
    public function the_owning_side_does_not_double_acknowledge_that_reversal_on_redelivery(): void
    {
        $chargeback = self::disputed('100.00', '100.00');
        $refund = self::pendingRefundOfTheSameCharge();
        $reversal = self::onAllocation(self::reversal('100.00'), 'evt-reversed', self::REVERSAL_CAUSATION);
        $chargeback->handle($reversal);
        $refund->handle($reversal);

        $chargeback->handle($reversal);
        $refund->handle($reversal);

        // Both remembered it on first sight, so neither acts on the redelivery — the owner does not
        // announce a second compensation, and the other still does not claim it.
        self::assertTrue($chargeback->reaction()->isEmpty());
        self::assertTrue($refund->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_an_unrelated_payload(): void
    {
        $process = self::watching();
        $process->handle(self::deliver(new stdClass(), 'evt-noise'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_routes_a_dispute_to_that_payment_and_an_allocation_fact_to_the_workflow(): void
    {
        self::assertSame(
            ProcessRouteKind::Scoped,
            ChargebackProcess::route(self::deliver(self::dispute(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            ChargebackProcess::route(self::onAllocation(self::reversal('100.00'), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::None,
            ChargebackProcess::route(self::deliver(new stdClass(), 'evt-r')->message)->kind,
        );
    }

    #[Test]
    public function it_correlates_every_subscribed_event_on_the_correlation_header(): void
    {
        $correlated = ChargebackProcess::correlateBy();

        self::assertSame(
            [
                PaymentInitiated::class,
                PaymentDisputed::class,
                PaymentDisputeResolved::class,
                AllocationReversed::class,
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
    public function a_process_resumed_from_persisted_state_carries_on_where_it_left_off(): void
    {
        // A runner rebuilds the saga from its store for every message. Starting from nothing would
        // forget the reversal in flight, and its acknowledgement would announce nothing.
        $persisted = self::disputed('100.00', '100.00')->state();
        $resumed = new ChargebackProcess(Duration::ofDays(14), $persisted);

        self::acknowledge($resumed, '100.00', 'evt-reversed');

        self::assertTrue(self::announcement($resumed)->reversed->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function it_is_stored_under_a_stable_process_type(): void
    {
        self::assertSame('chargeback', ChargebackProcess::type()->value);
    }

    #[Test]
    public function it_rejects_a_non_positive_evidence_window(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An evidence window must be strictly positive.');

        new ChargebackProcess(Duration::zero());
    }

    #[Test]
    public function it_refuses_to_report_a_decision_before_it_has_handled_anything(): void
    {
        $this->expectException(LogicException::class);

        new ChargebackProcess(Duration::ofDays(14))->reaction();
    }

    #[Test]
    public function accounting_against_a_compensation_that_commanded_nothing_changes_nothing(): void
    {
        $fresh = PaymentCompensationState::fresh();

        $accounted = $fresh->account(static fn(PendingMovement $movement): PendingMovement => $movement->record(
            EventId::fromString('evt-reversed'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            Money::of('100.00', 'GBP'),
        ));

        self::assertSame(PaymentCompensationPhase::Watching, $accounted->phase);
        self::assertFalse($accounted->isReversed());
        self::assertSame([], $accounted->reversedOrders());
    }

    #[Test]
    public function a_compensation_that_knows_its_payment_but_not_the_order_it_funded_has_not_started(): void
    {
        // A dispute names no order, so without one there is nothing to bound a reversal against. A
        // state rebuilt from storage in that shape is still waiting for its `billing.payment.initiated` —
        // and must take it when it comes, rather than treating itself as already started.
        $orderless = new PaymentCompensationState(
            PaymentCompensationPhase::Watching,
            Some(PaymentId::fromString(self::PAYMENT)),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
            None(),
        );

        self::assertFalse($orderless->isStarted());

        $process = new ChargebackProcess(Duration::ofDays(14), $orderless);
        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));

        self::assertTrue($process->state()->isStarted());
        self::assertSame(self::ORDER, $process->state()->order->expect('the initiation names the order')->value);
    }

    #[Test]
    public function remembering_a_message_twice_records_it_once(): void
    {
        // The lifetime-wide record is persisted with every message for the whole life of the
        // process, and callers record what they recognise without checking first.
        $event = EventId::fromString('evt-reversed');

        $state = PaymentCompensationState::fresh()->handled($event)->handled($event);

        self::assertCount(1, $state->handled);
        self::assertTrue($state->hasHandled($event));
    }

    /**
     * A refund of the very same charge, paid out and awaiting a reversal of the same amount against the
     * same obligation. Built here on purpose: the point of these two tests is that both sagas are
     * handed the identical message a runner would route to each of them.
     */
    private static function pendingRefundOfTheSameCharge(): RefundProcess
    {
        $refund = new RefundProcess(Duration::ofDays(3));
        $charge = RefundedCharge::of(
            PaymentId::fromString(self::PAYMENT),
            TransactionId::fromString('txn-charge'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
        );

        $refund->handle(self::deliver(self::initiated(), 'evt-initiated-refund'));
        $refund->handle(Delivery::of(
            self::TYPE,
            new RefundRequested(
                $charge,
                Money::of('100.00', 'GBP'),
                RefundReason::CustomerRequest,
                RefundRoute::toGateway(),
            ),
            'evt-requested',
            RefundId::fromString('refund-1'),
            self::PAYMENT,
        ));
        $refund->handle(Delivery::of(
            self::TYPE,
            new RefundSucceeded(TransactionId::fromString('txn-refund'), Instant::of(self::DISPUTED_AT)),
            'evt-succeeded',
            RefundId::fromString('refund-1'),
            self::PAYMENT,
            self::allocated_facts('100.00'),
        ));

        return $refund;
    }

    private static function process(): ChargebackProcess
    {
        return new ChargebackProcess(Duration::ofDays(14));
    }

    /** A process that knows its payment and the order that payment funded. */
    private static function watching(): ChargebackProcess
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));

        return $process;
    }

    /**
     * A process whose payment has been disputed for {@see $claimed}, where the payment had
     * allocated {@see $allocated} to the order.
     */
    private static function disputed(string $claimed, string $allocated): ChargebackProcess
    {
        $process = self::watching();
        $process->handle(self::deliver(
            self::dispute($claimed),
            'evt-disputed',
            self::allocated_facts($allocated),
            Instant::of(self::DISPUTED_AT),
        ));

        return $process;
    }

    private static function dispute_again(ChargebackProcess $process): void
    {
        $process->handle(self::deliver(
            self::dispute(),
            'evt-disputed-again',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT),
        ));
    }

    /** A reversal fact, carrying by default the causation this saga stamps on its own reversal. */
    private static function acknowledge(
        ChargebackProcess $process,
        string $amount,
        string $eventId,
        ?string $causation = self::REVERSAL_CAUSATION,
    ): void {
        $process->handle(self::onAllocation(self::reversal($amount), $eventId, $causation));
    }

    /** A dispute whose reversal has landed and whose resolution has put a restoration in flight. */
    private static function resolved(): ChargebackProcess
    {
        return self::resolvedFrom(self::watching());
    }

    private static function resolvedFrom(ChargebackProcess $process): ChargebackProcess
    {
        $process->handle(self::deliver(
            self::dispute('100.00'),
            'evt-disputed',
            self::allocated_facts('100.00'),
            Instant::of(self::DISPUTED_AT),
        ));
        self::acknowledge($process, '100.00', 'evt-reversed');
        $process->handle(self::deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            'evt-resolved',
        ));

        return $process;
    }

    /** An allocation fact on this payment's stream, optionally carrying the restoration's causation. */
    private static function allocated(
        ChargebackProcess $process,
        string $amount,
        string $eventId,
        ?string $causation = null,
    ): void {
        $process->handle(self::onAllocation(
            new AllocationRecorded(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of($amount, 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            $eventId,
            $causation,
        ));
    }

    /** The causation the saga stamps on the re-allocation it issues from the resolution. */
    private static function restorationCausation(): string
    {
        return 'evt-resolved#chargeback-restoration';
    }

    private static function closure(ChargebackProcess $process): PaymentDisputeClosed
    {
        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $closed = $notifications[0];
        self::assertInstanceOf(PaymentDisputeClosed::class, $closed);

        return $closed;
    }

    private static function reversalIn(object $command): ReverseAllocation
    {
        self::assertInstanceOf(ReverseAllocation::class, $command);

        return $command;
    }

    private static function allocationIn(object $command): AllocateFunding
    {
        self::assertInstanceOf(AllocateFunding::class, $command);

        return $command;
    }

    private static function announcement(ChargebackProcess $process): PaymentChargedBack
    {
        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $announcement = $notifications[0];
        self::assertInstanceOf(PaymentChargedBack::class, $announcement);

        return $announcement;
    }

    private static function armedDeadline(ChargebackProcess $process): DeadlineId
    {
        return $process->state()->deadline->expect('a disputed process holds its evidence window');
    }

    private static function reversal(string $amount): AllocationReversed
    {
        return new AllocationReversed(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of($amount, 'GBP'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
        );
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

    private static function onAllocation(object $payload, string $eventId, ?string $causation = null): ProcessInput
    {
        return Delivery::of(
            self::TYPE,
            $payload,
            $eventId,
            AllocationId::fromString('alloc-' . self::ORDER),
            self::PAYMENT,
            causation: $causation,
        );
    }

    private static function initiated(?string $order = self::ORDER): PaymentInitiated
    {
        return new PaymentInitiated(
            MethodFamily::Instant,
            Money::of('100.00', 'GBP'),
            Provider::fromString('stripe'),
            $order === null ? None() : Some(OrderId::fromString($order)),
            None(),
        );
    }

    private static function dispute(string $amount = '100.00'): PaymentDisputed
    {
        return new PaymentDisputed(
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'dispute', 'dp_1'),
            'gw-dispute-1',
            Instant::of(self::DISPUTED_AT),
        );
    }

    private static function target(string $amount): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString('alloc-' . self::ORDER),
            OrderId::fromString(self::ORDER),
            Money::of($amount, 'GBP'),
        );
    }

    /** Facts answering the per-source question this saga asks. */
    private static function allocated_facts(string $amount): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::allocatedBy('captured_payment:' . self::PAYMENT, OrderId::fromString(self::ORDER)),
            self::target($amount),
        );
    }
}
