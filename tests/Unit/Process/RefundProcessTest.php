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
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\PendingRefund;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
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
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\Notification\RefundOutcomeOverdue;
use JoelButcher\Billing\Core\Process\Notification\RefundReversalSettled;
use JoelButcher\Billing\Core\Process\Notification\RefundSettled;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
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

#[CoversClass(RefundProcess::class)]
#[CoversClass(RefundCoordinationState::class)]
#[CoversClass(PendingRefund::class)]
#[CoversClass(RefundOutcome::class)]
#[CoversClass(RefundSettled::class)]
#[CoversClass(RefundOutcomeOverdue::class)]
#[CoversClass(RefundReversalSettled::class)]
final class RefundProcessTest extends TestCase
{
    private const int REQUESTED_AT = Delivery::DEFAULT_RECORDED_AT;

    private const int PAID_OUT_AT = Delivery::DEFAULT_RECORDED_AT + 3_600;

    private const string TYPE = 'refund';

    private const string PAYMENT = 'payment-1';

    private const string ORDER = 'order-1';

    private const string REFUND = 'refund-1';

    #[Test]
    public function it_arms_a_balance_window_when_a_refund_is_requested_onto_balance(): void
    {
        // A balance refund instructs no provider, so there is no gateway to wait on — but
        // nothing else in this core drives it out of Requested either. Without a window of its
        // own, a consumer that never calls succeed()/fail() leaves it parked forever with no
        // alarm. So it gets a window too, just one with a different meaning: not "the gateway
        // has not come back", but "nobody confirmed the internal settlement".
        $process = self::requestedToBalance();

        $deadlines = $process->reaction()->deadlines();
        self::assertCount(1, $deadlines);
        $scheduled = $deadlines[0];
        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::REQUESTED_AT)->plus(Duration::ofDays(3))));
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
        self::assertTrue(self::refundIn($process)->deadline->isSome());
    }

    #[Test]
    public function it_escalates_an_overdue_balance_refund_without_concluding_a_failure(): void
    {
        $process = self::requestedToBalance();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::REQUESTED_AT)->plus(Duration::ofDays(3));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $alert = $notifications[0];
        self::assertInstanceOf(RefundOutcomeOverdue::class, $alert);
        self::assertSame(self::REFUND, $alert->refund->value);
        self::assertTrue($alert->expectedBy->isEqualTo($firedAt));

        // No verdict: the refund stays open for a late succeed()/fail().
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
        self::assertTrue(self::refundIn($process)->deadline->isNone());
    }

    #[Test]
    public function itStandsTheBalanceWindowDownWhenTheConsumerConfirmsSettlement(): void
    {
        // succeed() reaches this saga as an ordinary RefundSucceeded, exactly like a gateway
        // payout — compensate() does not branch on route, so the same standDown() applies.
        $process = self::requestedToBalance();
        self::assertTrue(self::refundIn($process)->deadline->isSome());

        self::succeed($process, '30.00');

        self::assertTrue(self::refundIn($process)->deadline->isNone());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_arms_the_gateway_window_when_a_refund_is_requested(): void
    {
        $process = self::requested();

        $deadlines = $process->reaction()->deadlines();
        self::assertCount(1, $deadlines);
        $scheduled = $deadlines[0];
        self::assertInstanceOf(ScheduleDeadline::class, $scheduled);
        self::assertTrue($scheduled->at->isEqualTo(Instant::of(self::REQUESTED_AT)->plus(Duration::ofDays(3))));
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_reverses_the_allocation_only_once_the_gateway_has_paid_out(): void
    {
        $process = self::requested();

        self::assertSame([], $process->reaction()->commands());

        self::succeed($process, '40.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $command = $commands[0]->command;
        self::assertInstanceOf(ReverseAllocation::class, $command);
        self::assertSame('alloc-order-1', $commands[0]->target->toString());
        self::assertSame(FundingSourceKind::CapturedPayment, $command->source->kind);
        self::assertSame(self::PAYMENT, $command->source->reference);
        self::assertTrue($command->amount->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($command->obligation->equals(ObligationRef::forOrder(OrderId::fromString(self::ORDER))));
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_asks_what_the_original_charge_still_has_allocated(): void
    {
        $process = self::requested();

        $request = $process
            ->requires(self::onRefund(self::REFUND, self::succeeded(), 'evt-succeeded')->message)
            ->expect('a payout always asks for a bound');

        self::assertSame(FactKind::AllocatedBySource, $request->kind);
        self::assertSame(
            'captured_payment:payment-1',
            $request->fundingSource->expect('a per-source request names its source'),
        );
    }

    #[Test]
    public function it_asks_for_nothing_on_events_that_move_no_money(): void
    {
        $process = self::requested();

        self::assertTrue(
            $process->requires(self::onRefund(self::REFUND, self::failure(), 'evt-failed')->message)->isNone(),
        );
    }

    #[Test]
    public function it_asks_for_nothing_before_it_knows_the_payment(): void
    {
        $process = self::process();

        self::assertTrue(
            $process->requires(self::onRefund(self::REFUND, self::succeeded(), 'evt-s')->message)->isNone(),
        );
    }

    #[Test]
    public function it_stands_the_gateway_window_down_when_the_gateway_pays_out(): void
    {
        $process = self::requested();
        $armed = self::armedDeadline($process);

        self::succeed($process, '40.00');

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertInstanceOf(CancelDeadline::class, $cancelled[0]);
        self::assertTrue($cancelled[0]->id()->equals($armed));
    }

    #[Test]
    public function it_tells_nobody_until_the_reversal_has_been_acknowledged(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        self::assertSame([], $process->reaction()->notifications());

        self::acknowledge($process, '30.00', 'evt-reversed');

        $settled = self::settlement($process);
        self::assertSame(self::REFUND, $settled->refund->value);
        self::assertSame(self::ORDER, $settled->order->value);
        self::assertTrue($settled->refunded->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->reversed->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->shortfall()->isEqualTo(Money::zero('GBP')));
        self::assertTrue($settled->paidOutAt->isEqualTo(Instant::of(self::PAID_OUT_AT)));
        self::assertSame(RefundOutcome::Settled, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_reverses_only_what_the_charge_still_has_allocated_and_reports_the_gap(): void
    {
        // The charge was for 100 but a chargeback already took 70 of it back out, so only 30 is
        // left for this 100 refund to reverse.
        $process = self::requested('100.00');
        self::succeed($process, '30.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertTrue(self::reversalIn($commands[0]->command)->amount->isEqualTo(Money::of('30.00', 'GBP')));

        self::acknowledge($process, '30.00', 'evt-reversed');

        $settled = self::settlement($process);
        self::assertTrue($settled->refunded->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($settled->reversed->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->shortfall()->isEqualTo(Money::of('70.00', 'GBP')));
    }

    #[Test]
    public function it_settles_a_payout_the_charge_had_nothing_left_to_answer_for(): void
    {
        $process = self::requested();

        self::succeed($process, '0.00');

        self::assertSame([], $process->reaction()->commands());
        $settled = self::settlement($process);
        self::assertTrue($settled->reversed->isEqualTo(Money::zero('GBP')));
        self::assertTrue($settled->shortfall()->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function it_does_not_throw_inside_a_consumer_on_a_non_positive_refund(): void
    {
        $process = self::requested('0.00');

        self::succeed($process, '40.00');

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::settlement($process)->reversed->isEqualTo(Money::zero('GBP')));
    }

    #[Test]
    public function it_compensates_nothing_when_the_gateway_refuses_the_refund(): void
    {
        $process = self::requested();
        $armed = self::armedDeadline($process);

        $process->handle(self::onRefund(self::REFUND, self::failure(), 'evt-failed'));

        // Nothing left the business, so there is nothing to put back.
        self::assertSame([], $process->reaction()->commands());
        self::assertSame([], $process->reaction()->notifications());

        $cancelled = $process->reaction()->deadlines();
        self::assertCount(1, $cancelled);
        self::assertTrue($cancelled[0]->id()->equals($armed));
        self::assertSame(RefundOutcome::Failed, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_reverses_nothing_for_a_payout_of_a_refund_that_already_failed(): void
    {
        $process = self::requested();
        $process->handle(self::onRefund(self::REFUND, self::failure(), 'evt-failed'));

        self::succeed($process, '40.00');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_failure_for_a_refund_it_does_not_follow(): void
    {
        $process = self::requested();

        $process->handle(self::onRefund('refund-other', self::failure(), 'evt-failed'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_ignores_a_redelivered_failure(): void
    {
        $process = self::requested();
        $process->handle(self::onRefund(self::REFUND, self::failure(), 'evt-failed'));

        $process->handle(self::onRefund(self::REFUND, self::failure(), 'evt-failed-again'));

        // The window was already stood down; standing it down again would be a second effect for a
        // refund that has already had its answer.
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_failure_arriving_after_the_gateway_paid_out(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::onRefund(self::REFUND, self::failure(), 'evt-failed'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_escalates_a_gateway_that_never_answers_without_concluding_a_failure(): void
    {
        $process = self::requested();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::REQUESTED_AT)->plus(Duration::ofDays(3));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $alert = $notifications[0];
        self::assertInstanceOf(RefundOutcomeOverdue::class, $alert);
        self::assertSame(self::REFUND, $alert->refund->value);
        self::assertTrue($alert->expectedBy->isEqualTo($firedAt));

        // No verdict: the refund stays open for a late answer.
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
        self::assertTrue(self::refundIn($process)->deadline->isNone());
    }

    #[Test]
    public function it_still_reverses_a_payout_that_arrives_after_the_window_elapsed(): void
    {
        $process = self::requested();
        $armed = self::armedDeadline($process);
        $process->handle(self::deliver(new DeadlineFired($armed, Instant::of(self::REQUESTED_AT + 10)), 'evt-fired'));

        self::succeed($process, '40.00');

        // The whole point of not failing on the window: a late payout still lands.
        self::assertCount(1, $process->reaction()->commands());
    }

    #[Test]
    public function it_escalates_nothing_for_a_deadline_no_refund_holds(): void
    {
        $process = self::requested();

        $process->handle(self::deliver(
            new DeadlineFired(DeadlineId::fromString('some-other-window'), Instant::of(self::REQUESTED_AT + 10)),
            'evt-fired',
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_escalates_only_once_for_a_redelivered_firing(): void
    {
        $process = self::requested();
        $armed = self::armedDeadline($process);
        $firedAt = Instant::of(self::REQUESTED_AT + 10);
        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired'));

        $process->handle(self::deliver(new DeadlineFired($armed, $firedAt), 'evt-fired-again'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_does_not_re_arm_the_window_when_the_request_is_redelivered(): void
    {
        $process = self::requested();

        $process->handle(self::onRefund(
            self::REFUND,
            self::request('30.00'),
            'evt-requested-again',
            recordedAt: Instant::of(self::REQUESTED_AT + 600),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_reverses_nothing_a_second_time_when_the_payout_is_redelivered(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        self::succeed($process, '40.00', 'evt-succeeded-again');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_counts_a_redelivered_reversal_only_once(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');
        self::acknowledge($process, '30.00', 'evt-reversed');

        self::acknowledge($process, '30.00', 'evt-reversed');

        self::assertSame([], $process->reaction()->notifications());
    }

    #[Test]
    public function it_follows_two_overlapping_partial_refunds_independently(): void
    {
        $process = self::watching();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $armedA = self::refundIn($process, 'refund-a')->deadline->expect('refund a holds its window');
        $process->handle(self::onRefund('refund-b', self::request('20.00'), 'evt-requested-b'));
        $armedB = self::refundIn($process, 'refund-b')->deadline->expect('refund b holds its window');

        self::assertFalse($armedA->equals($armedB));

        // Refund b fails; refund a's window must be untouched.
        $process->handle(self::onRefund('refund-b', self::failure(), 'evt-failed-b'));

        self::assertSame(RefundOutcome::Failed, self::refundIn($process, 'refund-b')->outcome);
        self::assertSame(RefundOutcome::Requested, self::refundIn($process, 'refund-a')->outcome);
        self::assertTrue(self::refundIn($process, 'refund-a')->deadline->expect('still armed')->equals($armedA));
    }

    #[Test]
    public function a_redelivered_reversal_settles_exactly_one_of_two_equal_refunds(): void
    {
        // The reversal facts for two equal refunds are indistinguishable on the wire, so a
        // per-refund dedupe would let the redelivery fall through and settle the second one on
        // money that moved only once.
        $process = self::watching();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $process->handle(self::onRefund('refund-b', self::request('30.00'), 'evt-requested-b'));
        self::succeed($process, '100.00', 'evt-succeeded-a', 'refund-a');
        self::succeed($process, '100.00', 'evt-succeeded-b', 'refund-b');

        self::acknowledge($process, '30.00', 'evt-reversed', 'refund-a');
        self::acknowledge($process, '30.00', 'evt-reversed', 'refund-a');

        // Causation names the owner outright, so the duplicate cannot fall through to the other —
        // and the process-wide record means it cannot re-settle its own either.
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-a')->outcome);
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process, 'refund-b')->outcome);
        self::assertTrue($process->reaction()->isEmpty(), 'the duplicate must announce nothing');
    }

    #[Test]
    public function it_settles_the_second_of_two_equal_refunds_on_its_own_distinct_reversal(): void
    {
        $process = self::watching();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $process->handle(self::onRefund('refund-b', self::request('30.00'), 'evt-requested-b'));
        self::succeed($process, '100.00', 'evt-succeeded-a', 'refund-a');
        self::succeed($process, '100.00', 'evt-succeeded-b', 'refund-b');
        self::acknowledge($process, '30.00', 'evt-reversed-1', 'refund-a');

        self::acknowledge($process, '30.00', 'evt-reversed-2', 'refund-b');

        // Two genuinely distinct reversals settle both — the dedupe is by event identity, never by
        // payload value.
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-a')->outcome);
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-b')->outcome);
    }

    #[Test]
    public function it_keeps_a_refund_requested_before_the_payment_fact_arrives(): void
    {
        // `billing.refund.requested` is cross-stream and dispatch is unordered, so it can arrive first.
        // Discarding it would lose a refund the customer has been promised.
        $process = self::process();

        $process->handle(self::onRefund(self::REFUND, self::request('30.00'), 'evt-requested'));

        self::assertTrue($process->state()->tracks(RefundId::fromString(self::REFUND)));
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertFalse($process->state()->isStarted());
    }

    #[Test]
    public function it_reverses_a_buffered_payout_with_no_redelivery_at_all(): void
    {
        $process = self::process();
        $process->handle(self::onRefund(self::REFUND, self::request('30.00'), 'evt-requested'));

        // The payout cannot be acted on yet — the order is still unknown — but it IS a fact, so it
        // is recorded rather than dropped.
        self::succeed($process, '40.00');
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
        self::assertTrue(self::refundIn($process)->awaitsReversal());

        // The gateway HAS answered, so its window is finished with — leaving it armed would alert on a
        // refund that has already been paid out.
        self::assertCount(1, $process->reaction()->deadlines());
        self::assertTrue(self::refundIn($process)->deadline->isNone());

        // Now the prerequisite arrives. Nothing is redelivered — at-least-once promises one
        // delivery, not another one after an unrelated prerequisite has changed — so the reversal
        // must go out on the strength of what was already recorded.
        $process->handle(self::deliver(self::initiated(), 'evt-initiated', self::allocated('40.00')));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertTrue(self::reversalIn($commands[0]->command)->amount->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);

        self::acknowledge($process, '30.00', 'evt-reversed');
        self::assertSame(RefundOutcome::Settled, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_resumes_two_buffered_payouts_together(): void
    {
        $process = self::process();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $process->handle(self::onRefund('refund-b', self::request('20.00'), 'evt-requested-b'));
        self::succeed($process, '100.00', 'evt-succeeded-a', 'refund-a');
        self::succeed($process, '100.00', 'evt-succeeded-b', 'refund-b');

        $process->handle(self::deliver(self::initiated(), 'evt-initiated', self::allocated('100.00')));

        self::assertCount(2, $process->reaction()->commands());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process, 'refund-a')->outcome);
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process, 'refund-b')->outcome);
    }

    #[Test]
    public function buffered_payouts_consume_a_rolling_bound_and_report_their_own_shortfall(): void
    {
        // Three payouts of 30.00 against 50.00 still allocated. Reusing the full bound for each would
        // command 90.00 of reversals — money the charge never had allocated — and leave expectations
        // that no fact could ever satisfy.
        $process = self::process();

        foreach (['refund-a', 'refund-b', 'refund-c'] as $refund) {
            $process->handle(self::onRefund($refund, self::request('30.00'), "evt-requested-{$refund}"));
            self::succeed($process, '50.00', "evt-succeeded-{$refund}", $refund);
        }

        $process->handle(self::deliver(self::initiated(), 'evt-initiated', self::allocated('50.00')));

        $commands = $process->reaction()->commands();
        self::assertCount(2, $commands);
        self::assertTrue(self::reversalIn($commands[0]->command)->amount->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue(self::reversalIn($commands[1]->command)->amount->isEqualTo(Money::of('20.00', 'GBP')));

        // The third had nothing left to come out of, so it settles at once and says so.
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-c')->outcome);

        $settled = $process->reaction()->notifications();
        self::assertCount(1, $settled);
        $announcement = $settled[0];
        self::assertInstanceOf(RefundSettled::class, $announcement);
        self::assertSame('refund-c', $announcement->refund->value);
        self::assertTrue($announcement->reversed->isEqualTo(Money::zero('GBP')));
        self::assertTrue($announcement->shortfall()->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function it_asks_for_a_bound_on_the_payment_fact_only_when_a_payout_is_buffered(): void
    {
        $process = self::process();
        $initiation = self::deliver(self::initiated(), 'evt-initiated')->message;

        // Nothing buffered: the payment fact needs no facts of its own.
        self::assertTrue($process->requires($initiation)->isNone());

        $process->handle(self::onRefund(self::REFUND, self::request('30.00'), 'evt-requested'));
        self::succeed($process, '40.00');

        $request = $process->requires($initiation)->expect('a buffered payout needs its bound');
        self::assertSame(FactKind::AllocatedBySource, $request->kind);
    }

    #[Test]
    public function it_asks_for_no_bound_when_the_payment_fact_is_on_a_foreign_stream(): void
    {
        $process = self::process();
        $process->handle(self::onRefund(self::REFUND, self::request('30.00'), 'evt-requested'));
        self::succeed($process, '40.00');

        // A `billing.payment.initiated` recorded on something other than a payment stream is a wiring fault:
        // there is no payment to key a funding source on, so there is no question to ask.
        $foreign = Delivery::of(
            self::TYPE,
            self::initiated(),
            'evt-initiated',
            OrderId::fromString(self::ORDER),
            self::PAYMENT,
        )->message;

        self::assertTrue($process->requires($foreign)->isNone());
    }

    #[Test]
    public function it_leaves_a_buffered_payout_buffered_when_the_facts_cannot_answer(): void
    {
        // The prerequisite arrived but the read model still cannot answer for the order. The payout
        // must stay recorded rather than being consumed against a bound nobody supplied.
        $process = self::process();
        $process->handle(self::onRefund(self::REFUND, self::request('30.00'), 'evt-requested'));
        self::succeed($process, '40.00');

        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::refundIn($process)->awaitsReversal());
    }

    #[Test]
    public function it_keeps_a_payout_buffered_when_the_facts_could_not_answer(): void
    {
        // A stale read model is not a reason to strand a refund the gateway has already paid out.
        $process = self::requested();

        $process->handle(self::onRefund(self::REFUND, self::succeeded(), 'evt-succeeded'));

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue(self::refundIn($process)->awaitsReversal());
        self::assertTrue(self::refundIn($process)->deadline->isNone());
    }

    #[Test]
    public function an_unmatched_reversal_does_not_settle_a_refund_that_starts_reversing_later(): void
    {
        // The reversal is delivered while nothing is outstanding — it belongs to a chargeback on the
        // same charge, or simply arrived early. Recording it only on a successful match would leave
        // it eligible to be "first delivered" again once an equal refund began reversing.
        $process = self::requested();
        self::acknowledge($process, '30.00', 'evt-reversed', 'refund-1');

        self::succeed($process, '40.00');
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);

        self::acknowledge($process, '30.00', 'evt-reversed', 'refund-1');

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_settles_each_of_two_overlapping_refunds_against_its_own_reversal(): void
    {
        $process = self::watching();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $process->handle(self::onRefund('refund-b', self::request('20.00'), 'evt-requested-b'));

        self::succeed($process, '100.00', 'evt-succeeded-a', 'refund-a');
        self::succeed($process, '100.00', 'evt-succeeded-b', 'refund-b');

        self::acknowledge($process, '20.00', 'evt-reversed-b', 'refund-b');
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-b')->outcome);
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process, 'refund-a')->outcome);

        self::acknowledge($process, '30.00', 'evt-reversed-a', 'refund-a');
        self::assertSame(RefundOutcome::Settled, self::refundIn($process, 'refund-a')->outcome);
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_of_a_different_amount(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        // Carrying this refund's own causation: naming the right flow is necessary, never sufficient.
        self::acknowledge($process, '10.00', 'evt-reversed');

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty(), 'a reversal that settles nothing announces nothing');
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_against_a_different_obligation(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::onAllocation(
            new AllocationReversed(
                CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
                Money::of('30.00', 'GBP'),
                ObligationRef::forLine(OrderId::fromString(self::ORDER), LineId::fromString('line-1')),
            ),
            'evt-reversed',
            self::causationFor(self::REFUND),
        ));

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_naming_a_different_source(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::onAllocation(
            new AllocationReversed(
                FundingSourceRef::lenderAdvance('advance-1'),
                Money::of('30.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-reversed',
            self::causationFor(self::REFUND),
        ));

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_on_a_stream_it_never_commanded(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(Delivery::of(
            self::TYPE,
            self::reversal('30.00'),
            'evt-reversed',
            AllocationId::fromString('alloc-other'),
            self::PAYMENT,
            causation: self::causationFor(self::REFUND),
        ));

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_caused_by_another_flow_on_the_same_charge(): void
    {
        // A chargeback on this charge reverses the same source against the same obligation on the same
        // stream, for the same amount — the one fact nothing in the payload can tell apart. Its own
        // causation is what keeps it from being compensated a second time as this refund.
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::onAllocation(self::reversal('30.00'), 'evt-reversed', 'dispute-1#chargeback-reversal'));

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_treats_a_malformed_causation_header_as_no_causation_at_all(): void
    {
        // A wiring fault on the envelope must stall the acknowledgement, never wedge the consumer.
        $process = self::requested();
        self::succeed($process, '40.00');
        $input = self::onAllocation(self::reversal('30.00'), 'evt-reversed');

        $process->handle(
            new ProcessInput(
                $input->process,
                $input->message->withHeader(MessageHeaders::CAUSATION_ID, 42),
                $input->facts,
            ),
        );

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function a_reversal_seen_before_another_fact_is_still_recognised_when_redelivered(): void
    {
        // The process-wide record is a history, not a last-seen marker: a later, unrelated reversal
        // must not make an earlier one eligible to be "first delivered" again.
        $process = self::requested();
        self::acknowledge($process, '30.00', 'evt-reversed-early', 'refund-1');
        $process->handle(self::onAllocation(
            self::reversal('30.00'),
            'evt-reversed-chargeback',
            'dispute-1#chargeback-reversal',
        ));
        self::succeed($process, '40.00');

        self::acknowledge($process, '30.00', 'evt-reversed-early', 'refund-1');

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_escalates_the_refund_whose_window_fired_and_leaves_the_other_armed(): void
    {
        $process = self::watching();
        $process->handle(self::onRefund('refund-a', self::request('30.00'), 'evt-requested-a'));
        $process->handle(self::onRefund('refund-b', self::request('20.00'), 'evt-requested-b'));
        $armedA = self::refundIn($process, 'refund-a')->deadline->expect('refund a holds its window');
        $armedB = self::refundIn($process, 'refund-b')->deadline->expect('refund b holds its window');
        $firedAt = Instant::of(self::REQUESTED_AT)->plus(Duration::ofDays(3));

        // Refund b's window, so the search has to look past refund a to find its holder.
        $process->handle(self::deliver(new DeadlineFired($armedB, $firedAt), 'evt-fired-b'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        self::assertInstanceOf(RefundOutcomeOverdue::class, $notifications[0]);
        self::assertSame('refund-b', $notifications[0]->refund->value);
        self::assertTrue(self::refundIn($process, 'refund-b')->deadline->isNone());
        self::assertTrue(self::refundIn($process, 'refund-a')->deadline->expect('still armed')->equals($armedA));
    }

    #[Test]
    public function each_route_names_its_window_after_the_request_that_armed_it(): void
    {
        // The deadline id is what the scheduler stores and fires back, so it is derived — never
        // generated — from the request, with the route in its purpose.
        self::assertTrue(
            self::armedDeadline(self::requested())
                ->equals(DeadlineId::fromString('evt-requested#refund-gateway-window')),
        );
        self::assertTrue(
            self::armedDeadline(self::requestedToBalance())
                ->equals(DeadlineId::fromString('evt-requested#refund-balance-window')),
        );
    }

    #[Test]
    public function a_process_resumed_from_its_stored_state_carries_on_where_it_left_off(): void
    {
        // The runner rebuilds the saga from the state store between messages. A resumed process that
        // started afresh would have forgotten the payment, and could never bound a reversal again.
        $resumed = new RefundProcess(Duration::ofDays(3), self::requested()->state());

        self::succeed($resumed, '40.00');

        self::assertCount(1, $resumed->reaction()->commands());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($resumed)->outcome);
    }

    #[Test]
    public function it_acknowledges_nothing_for_a_reversal_not_recorded_on_an_allocation_stream(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::deliver(self::reversal('30.00'), 'evt-reversed'));

        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_acknowledges_nothing_before_it_knows_the_payment(): void
    {
        $process = self::process();

        $process->handle(self::onAllocation(self::reversal('30.00'), 'evt-reversed'));

        self::assertSame([], $process->state()->refunds);
    }

    #[Test]
    public function it_acknowledges_nothing_when_no_refund_is_reversing(): void
    {
        $process = self::requested();

        self::acknowledge($process, '30.00', 'evt-reversed');

        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_ignores_a_refund_raised_against_another_payments_charge(): void
    {
        $process = self::watching();

        $process->handle(self::onRefund(
            self::REFUND,
            new RefundRequested(
                RefundedCharge::of(
                    PaymentId::fromString('payment-2'),
                    TransactionId::fromString('txn-charge'),
                    self::reference(),
                ),
                Money::of('30.00', 'GBP'),
                RefundReason::CustomerRequest,
                RefundRoute::toGateway(),
            ),
            'evt-requested',
        ));

        self::assertSame([], $process->state()->refunds);
    }

    #[Test]
    public function it_ignores_a_refund_request_not_recorded_on_a_refund_stream(): void
    {
        $process = self::watching();
        $process->handle(self::deliver(self::request('30.00'), 'evt-requested'));

        self::assertSame([], $process->state()->refunds);
    }

    #[Test]
    public function it_ignores_a_refund_fact_for_a_refund_it_does_not_follow(): void
    {
        $process = self::requested();

        $process->handle(self::onRefund('refund-other', self::succeeded(), 'evt-succeeded'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_ignores_a_refund_fact_not_recorded_on_a_refund_stream(): void
    {
        $process = self::requested();

        $process->handle(self::deliver(self::succeeded(), 'evt-succeeded', self::allocated('40.00')));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_moves_no_money_when_the_facts_answer_a_different_bound(): void
    {
        $process = self::requested();

        $process->handle(self::onRefund(
            self::REFUND,
            self::succeeded(),
            'evt-succeeded',
            ProcessFacts::forRequest(FactRequest::outstanding(OrderId::fromString(self::ORDER)), self::target('40.00')),
        ));

        // No money moves on a bound that answers a different question — but the payout is still a fact,
        // so it is buffered and its finished window stood down.
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(RefundOutcome::Requested, self::refundIn($process)->outcome);
        self::assertTrue(self::refundIn($process)->awaitsReversal());
    }

    #[Test]
    public function a_payout_buffered_on_an_unanswerable_bound_still_resumes(): void
    {
        // A payout buffers on two causes: the payment being unknown, and the bound being
        // unanswerable. Only the first implies the saga has not started, so gating the resume on
        // that stranded the second for good.
        $process = self::requested();

        $process->handle(self::onRefund(
            self::REFUND,
            self::succeeded(),
            'evt-succeeded',
            ProcessFacts::forRequest(FactRequest::outstanding(OrderId::fromString(self::ORDER)), self::target('40.00')),
        ));
        self::assertTrue(self::refundIn($process)->awaitsReversal(), 'Arrange: the payout must be buffered.');

        // The payment fact is redelivered, this time with a bound the read side could answer.
        $process->handle(self::deliver(self::initiated(), 'evt-initiated-again', self::allocated('40.00')));

        self::assertCount(1, $process->reaction()->commands(), 'The buffered payout must be reversed.');
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
        self::assertFalse(self::refundIn($process)->awaitsReversal());
    }

    #[Test]
    public function a_redelivered_initiation_with_nothing_buffered_changes_nothing(): void
    {
        // Kills the `!isStarted()` guard: identity is still learned exactly once, so a redelivery
        // that has nothing to resume must be inert rather than re-opening the saga.
        $process = self::requested();
        $before = self::refundIn($process)->outcome;

        $process->handle(self::deliver(self::initiated(), 'evt-initiated-again', self::allocated('40.00')));

        self::assertTrue($process->reaction()->isEmpty(), 'A redelivery with nothing buffered must decide nothing.');
        self::assertSame($before, self::refundIn($process)->outcome);
    }

    #[Test]
    public function it_ignores_a_payment_that_funds_no_order(): void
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
    public function it_does_not_relearn_the_payment_from_a_redelivered_initiation(): void
    {
        $process = self::watching();

        $process->handle(self::deliver(self::initiated(order: 'order-9'), 'evt-initiated-again'));

        self::assertSame(self::ORDER, $process->state()->order->expect('the order is known')->value);
    }

    #[Test]
    public function it_ignores_an_unrelated_payload(): void
    {
        $process = self::requested();
        $process->handle(self::deliver(new stdClass(), 'evt-noise'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function it_routes_a_refund_request_to_the_payment_its_charge_names(): void
    {
        $route = RefundProcess::route(self::onRefund(self::REFUND, self::request('30.00'), 'evt-r')->message);

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::PAYMENT], $route->scopes);
    }

    #[Test]
    public function it_routes_a_payment_initiation_to_that_payment_and_later_refund_facts_to_the_workflow(): void
    {
        self::assertSame(
            ProcessRouteKind::Scoped,
            RefundProcess::route(self::deliver(self::initiated(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onRefund(self::REFUND, self::succeeded(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onRefund(self::REFUND, self::failure(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onAllocation(self::reversal('30.00'), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::deliver(
                new DeadlineFired(DeadlineId::fromString('d'), Instant::of(self::REQUESTED_AT)),
                'evt-r',
            )->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onRefund(self::REFUND, self::refundReversed(), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onAllocation(self::restored('30.00'), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::Workflow,
            RefundProcess::route(self::onAllocation(self::respilled('30.00'), 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::None,
            RefundProcess::route(self::deliver(new stdClass(), 'evt-r')->message)->kind,
        );
    }

    #[Test]
    public function it_correlates_every_subscribed_event_on_the_correlation_header(): void
    {
        $correlated = RefundProcess::correlateBy();

        self::assertSame(
            [
                PaymentInitiated::class,
                RefundRequested::class,
                RefundSucceeded::class,
                RefundFailed::class,
                AllocationReversed::class,
                DeadlineFired::class,
                RefundReversed::class,
                AllocationRecorded::class,
                AllocationOverpaymentDetected::class,
            ],
            Vec\keys($correlated),
        );

        foreach ($correlated as $header) {
            self::assertSame(MessageHeaders::CORRELATION_ID, $header);
        }
    }

    #[Test]
    public function it_never_completes_because_a_charge_can_be_refunded_again(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');
        self::acknowledge($process, '30.00', 'evt-reversed');

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function it_is_stored_under_a_stable_process_type(): void
    {
        self::assertSame('refund_coordination', RefundProcess::type()->value);
    }

    #[Test]
    public function it_rejects_a_non_positive_gateway_window(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A gateway window must be strictly positive.');

        new RefundProcess(Duration::zero());
    }

    #[Test]
    public function it_refuses_to_report_a_decision_before_it_has_handled_anything(): void
    {
        $this->expectException(LogicException::class);

        new RefundProcess(Duration::ofDays(3))->reaction();
    }

    #[Test]
    public function accounting_against_a_refund_that_commanded_nothing_changes_nothing(): void
    {
        $pending = PendingRefund::of(RefundId::fromString(self::REFUND), Money::of('30.00', 'GBP'));

        $accounted = $pending->account(static fn(PendingMovement $movement): PendingMovement => $movement->record(
            EventId::fromString('evt-reversed'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            Money::of('30.00', 'GBP'),
        ));

        self::assertSame(RefundOutcome::Requested, $accounted->outcome);
        self::assertTrue($accounted->movement->isNone());
    }

    private static function process(): RefundProcess
    {
        return new RefundProcess(Duration::ofDays(3));
    }

    /** A process that knows its payment and the order that payment funded. */
    private static function watching(): RefundProcess
    {
        $process = self::process();
        $process->handle(self::deliver(self::initiated(), 'evt-initiated'));

        return $process;
    }

    /** A process following one requested refund, under its gateway window. */
    private static function requested(string $amount = '30.00'): RefundProcess
    {
        $process = self::watching();
        $process->handle(self::onRefund(self::REFUND, self::request($amount), 'evt-requested'));

        return $process;
    }

    /** A process following one refund requested onto stored balance, under its balance window. */
    private static function requestedToBalance(string $amount = '30.00'): RefundProcess
    {
        $process = self::watching();
        $process->handle(self::onRefund(self::REFUND, self::requestToBalance($amount), 'evt-requested'));

        return $process;
    }

    /** The gateway paid out; the charge still has {@see $stillAllocated} allocated. */
    private static function succeed(
        RefundProcess $process,
        string $stillAllocated,
        string $eventId = 'evt-succeeded',
        string $refund = self::REFUND,
    ): void {
        $process->handle(self::onRefund($refund, self::succeeded(), $eventId, self::allocated($stillAllocated)));
    }

    /** A reversal fact, carrying by default the causation the named refund's own reversal was issued with. */
    private static function acknowledge(
        RefundProcess $process,
        string $amount,
        string $eventId,
        string $refund = self::REFUND,
    ): void {
        $process->handle(self::onAllocation(self::reversal($amount), $eventId, self::causationFor($refund)));
    }

    /** The causation the saga derives for one refund's reversal — one refund, one reversal. */
    private static function causationFor(string $refund): string
    {
        return "{$refund}#refund-reversal";
    }

    private static function refundIn(RefundProcess $process, string $refund = self::REFUND): PendingRefund
    {
        return $process->state()->refund(RefundId::fromString($refund))->expect('this refund is being followed');
    }

    private static function armedDeadline(RefundProcess $process): DeadlineId
    {
        return self::refundIn($process)->deadline->expect('a requested refund holds its gateway window');
    }

    private static function settlement(RefundProcess $process): RefundSettled
    {
        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        $settled = $notifications[0];
        self::assertInstanceOf(RefundSettled::class, $settled);

        return $settled;
    }

    private static function reversalIn(object $command): ReverseAllocation
    {
        self::assertInstanceOf(ReverseAllocation::class, $command);

        return $command;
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

    /** A fact recorded on one Refund stream, delivered to this payment's process. */
    private static function onRefund(
        string $refund,
        object $payload,
        string $eventId,
        ?ProcessFacts $facts = null,
        ?Instant $recordedAt = null,
    ): ProcessInput {
        return Delivery::of(
            self::TYPE,
            $payload,
            $eventId,
            RefundId::fromString($refund),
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

    private static function requestToBalance(string $amount): RefundRequested
    {
        return new RefundRequested(
            RefundedCharge::of(
                PaymentId::fromString(self::PAYMENT),
                TransactionId::fromString('txn-charge'),
                self::reference(),
            ),
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );
    }

    private static function request(string $amount): RefundRequested
    {
        return new RefundRequested(
            RefundedCharge::of(
                PaymentId::fromString(self::PAYMENT),
                TransactionId::fromString('txn-charge'),
                self::reference(),
            ),
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
        );
    }

    private static function succeeded(): RefundSucceeded
    {
        return new RefundSucceeded(TransactionId::fromString('txn-refund'), Instant::of(self::PAID_OUT_AT));
    }

    private static function failure(): RefundFailed
    {
        return new RefundFailed(
            new GatewayError(Provider::fromString('stripe'), 'refund_failed', 'Refund failed.', false, None()),
            Instant::of(self::PAID_OUT_AT),
        );
    }

    private static function reversal(string $amount): AllocationReversed
    {
        return new AllocationReversed(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of($amount, 'GBP'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
        );
    }

    private static function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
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
    private static function allocated(string $amount): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::allocatedBy('captured_payment:' . self::PAYMENT, OrderId::fromString(self::ORDER)),
            self::target($amount),
        );
    }

    // ------------------------------------------------- A refund reversed after success --

    private const int REVERSED_AT = Delivery::DEFAULT_RECORDED_AT + 7_200;

    private static function refundReversed(): RefundReversed
    {
        return new RefundReversed(
            TransactionId::fromString('txn-reversal'),
            new GatewayError(Provider::fromString('stripe'), 'card_closed', 'Closed.', false, None()),
            Instant::of(self::REVERSED_AT),
        );
    }

    private static function reverseRefund(RefundProcess $process, string $eventId = 'evt-reversed'): void
    {
        $process->handle(self::onRefund(self::REFUND, self::refundReversed(), $eventId));
    }

    private static function restorationCausation(string $refund = self::REFUND): string
    {
        return "{$refund}#refund-restoration";
    }

    private static function restored(string $amount): AllocationRecorded
    {
        return new AllocationRecorded(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of($amount, 'GBP'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
        );
    }

    private static function respilled(string $amount): AllocationOverpaymentDetected
    {
        return new AllocationOverpaymentDetected(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of($amount, 'GBP'),
        );
    }

    /** A refund of 30.00 paid out, its reversal commanded and acknowledged. */
    private static function settled(): RefundProcess
    {
        $process = self::requested();
        self::succeed($process, '40.00');
        self::acknowledge($process, '30.00', 'evt-reversal');

        return $process;
    }

    private static function restorationIn(RefundProcess $process): AllocateFunding
    {
        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertSame('alloc-' . self::ORDER, $commands[0]->target->toString());
        self::assertSame(self::restorationCausation(), $commands[0]->causation->expect('a restoration is caused'));
        $command = $commands[0]->command;
        self::assertInstanceOf(AllocateFunding::class, $command);

        return $command;
    }

    private static function reversalSettled(RefundProcess $process): RefundReversalSettled
    {
        $notifications = Vec\filter(
            $process->reaction()->notifications(),
            static fn(object $n): bool => $n instanceof RefundReversalSettled,
        );
        self::assertCount(1, $notifications);
        $settled = $notifications[0];
        self::assertInstanceOf(RefundReversalSettled::class, $settled);

        return $settled;
    }

    #[Test]
    public function aReversedRefundRestoresWhatItsReversalTookOut(): void
    {
        $process = self::settled();

        self::reverseRefund($process);

        $command = self::restorationIn($process);
        self::assertTrue($command->source->equals(CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT))));
        self::assertTrue($command->offered->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($command->capacity->funded->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($command->capacity->alreadyAllocated->isZero());
        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(RefundOutcome::Restoring, self::refundIn($process)->outcome);
    }

    #[Test]
    public function theRestorationSettlesWhenTheStreamRecordsIt(): void
    {
        $process = self::settled();
        self::reverseRefund($process);

        $process->handle(self::onAllocation(self::restored('30.00'), 'evt-restored', self::restorationCausation()));

        $settled = self::reversalSettled($process);
        self::assertTrue($settled->refund->equals(RefundId::fromString(self::REFUND)));
        self::assertTrue($settled->order->equals(OrderId::fromString(self::ORDER)));
        self::assertTrue($settled->refunded->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->restored->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->excess->isZero());
        self::assertTrue($settled->reversedAt->isEqualTo(Instant::of(self::REVERSED_AT)));
        self::assertSame(RefundOutcome::Reversed, self::refundIn($process)->outcome);
    }

    #[Test]
    public function aRestorationTheOrderNoLongerHasRoomForSettlesAsAnOverpayment(): void
    {
        $process = self::settled();
        self::reverseRefund($process);

        $process->handle(self::onAllocation(self::restored('10.00'), 'evt-restored', self::restorationCausation()));
        self::assertSame(RefundOutcome::Restoring, self::refundIn($process)->outcome);
        self::assertSame([], $process->reaction()->notifications());

        $process->handle(self::onAllocation(self::respilled('20.00'), 'evt-spilled', self::restorationCausation()));

        $settled = self::reversalSettled($process);
        self::assertTrue($settled->restored->isEqualTo(Money::of('10.00', 'GBP')));
        self::assertTrue($settled->excess->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertSame(RefundOutcome::Reversed, self::refundIn($process)->outcome);
    }

    #[Test]
    public function allocationFactsThisRestorationDidNotCauseFoldNothing(): void
    {
        $process = self::settled();
        self::reverseRefund($process);

        // The original capture's own fact, and one on another stream, look the same but were not caused here.
        $process->handle(self::onAllocation(self::restored('30.00'), 'evt-capture'));
        $process->handle(Delivery::of(
            self::TYPE,
            self::restored('30.00'),
            'evt-elsewhere',
            AllocationId::fromString('alloc-order-2'),
            self::PAYMENT,
            causation: self::restorationCausation(),
        ));
        $process->handle(self::onAllocation(
            new AllocationRecorded(
                CapturedPaymentSource::of(PaymentId::fromString('payment-2')),
                Money::of('30.00', 'GBP'),
                ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
            ),
            'evt-other-source',
            self::restorationCausation(),
        ));

        self::assertSame([], $process->reaction()->notifications());
        self::assertSame(RefundOutcome::Restoring, self::refundIn($process)->outcome);
    }

    #[Test]
    public function aRedeliveredRestorationFactCountsOnce(): void
    {
        $process = self::settled();
        self::reverseRefund($process);
        $process->handle(self::onAllocation(self::restored('10.00'), 'evt-restored', self::restorationCausation()));

        $process->handle(self::onAllocation(self::restored('10.00'), 'evt-restored', self::restorationCausation()));
        $process->handle(self::onAllocation(self::restored('10.00'), 'evt-restored', self::restorationCausation()));

        self::assertSame(RefundOutcome::Restoring, self::refundIn($process)->outcome);
    }

    #[Test]
    public function aRestorationFactAfterTheRefundIsReversedChangesNothing(): void
    {
        $process = self::settled();
        self::reverseRefund($process);
        $process->handle(self::onAllocation(self::restored('30.00'), 'evt-restored', self::restorationCausation()));

        $process->handle(self::onAllocation(self::respilled('30.00'), 'evt-late', self::restorationCausation()));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aRedeliveredReversalCommandsNothingAgain(): void
    {
        $process = self::settled();
        self::reverseRefund($process);

        self::reverseRefund($process, 'evt-reversed-again');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aReversalOfARefundThatHadNothingToReverseRestoresNothing(): void
    {
        $process = self::requested();
        self::succeed($process, '0.00');

        self::reverseRefund($process);

        self::assertSame([], $process->reaction()->commands());
        $settled = self::reversalSettled($process);
        self::assertTrue($settled->refunded->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($settled->restored->isZero());
        self::assertTrue($settled->excess->isZero());
        self::assertSame(RefundOutcome::Reversed, self::refundIn($process)->outcome);
    }

    #[Test]
    public function aReversalWhileTheAllocationReversalIsInFlightIsAppliedAfterIt(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        self::reverseRefund($process);
        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);

        self::acknowledge($process, '30.00', 'evt-reversal');

        self::assertCount(1, Vec\filter(
            $process->reaction()->notifications(),
            static fn(object $n): bool => $n instanceof RefundSettled,
        ));
        self::assertTrue(self::restorationIn($process)->offered->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function aReversalDeliveredBeforeThePayoutIsAppliedOnceTheRefundSettles(): void
    {
        $process = self::requested();

        self::reverseRefund($process);
        self::assertTrue($process->reaction()->isEmpty());

        self::succeed($process, '0.00');

        self::assertSame([], $process->reaction()->commands());
        self::reversalSettled($process);
        self::assertSame(RefundOutcome::Reversed, self::refundIn($process)->outcome);
    }

    #[Test]
    public function aReversalOfARefundThisProcessDoesNotFollowIsIgnored(): void
    {
        $process = self::settled();

        $process->handle(self::onRefund('refund-other', self::refundReversed(), 'evt-reversed'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aRestorationFactForARefundStillReversingIsIgnored(): void
    {
        $process = self::requested();
        self::succeed($process, '40.00');

        $process->handle(self::onAllocation(self::restored('30.00'), 'evt-restored', self::restorationCausation()));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(RefundOutcome::Reversing, self::refundIn($process)->outcome);
    }

    #[Test]
    public function anAllocationFactBeforeThePaymentIsKnownIsIgnored(): void
    {
        $process = self::process();

        $process->handle(self::onAllocation(self::restored('30.00'), 'evt-restored', self::restorationCausation()));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function newOutcomesKeepTheirStoredValues(): void
    {
        self::assertSame('restoring', RefundOutcome::Restoring->value);
        self::assertSame('reversed', RefundOutcome::Reversed->value);
    }
}
