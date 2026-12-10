<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Duration;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Process\Notification\CollectionUnallocated;
use JoelButcher\Billing\Core\Process\Notification\DirectDebitConfirmationOverdue;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that follows one mandate collection: it starts the confirmation window when the
 * collection is submitted to the scheme, allocates the money once the scheme confirms it, and
 * raises {@see FallbackPaymentMethodRequested} if the scheme rejects it.
 *
 * One instance per payment, scoped by payment id. Construct it with the window your scheme
 * normally takes to confirm (five banking days for BACS). An elapsed window raises
 * {@see DirectDebitConfirmationOverdue} and leaves the flow open, because a late confirmation is
 * ordinary and still has to be allocated.
 *
 * A confirmation your `ObligationTargetResolver` cannot place raises {@see CollectionUnallocated}
 * instead of being dropped, and the process stays open for a redelivery it can place.
 */
final class DirectDebitCollectionProcess implements ProcessManager
{
    private PaymentCollectionState $state;

    private ?ProcessReaction $reaction = null;

    /**
     * @param Duration $confirmationWindow how long the scheme is expected to take to confirm — five
     *                                     banking days for BACS, which the consumer configures
     */
    public function __construct(
        private readonly Duration $confirmationWindow,
        ?PaymentCollectionState $state = null,
    ) {
        if (!$confirmationWindow->isPositive()) {
            throw new DomainException('A confirmation window must be strictly positive.');
        }

        $this->state = $state ?? PaymentCollectionState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('direct_debit_collection');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            PaymentSubmitted::class => MessageHeaders::CORRELATION_ID,
            PaymentConfirmed::class => MessageHeaders::CORRELATION_ID,
            PaymentFailed::class => MessageHeaders::CORRELATION_ID,
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
            DeadlineFired::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /** One collection is one process, scoped by payment id. */
    public static function route(Message $message): ProcessRoute
    {
        return PaymentCollectionRouting::route($message);
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        if (!$message->payload() instanceof PaymentConfirmed) {
            return None();
        }

        // The OUTSTANDING bound: a confirmed collection is money IN, so a per-source figure
        // would plan against money that is already allocated.
        return $this->state->order->map(static fn(OrderId $order): FactRequest => FactRequest::outstanding($order));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof PaymentInitiated) {
            $this->start($input, $payload);
        } elseif ($payload instanceof PaymentSubmitted) {
            $this->submit($input, $payload);
        } elseif ($payload instanceof PaymentConfirmed) {
            $this->confirm($input, $payload);
        } elseif ($payload instanceof PaymentFailed) {
            $this->fail($input);
        } elseif ($payload instanceof DeadlineFired) {
            $this->escalate($input, $payload);
        } else {
            $this->state = PaymentCollectionAccounting::fold($this->state, $input, $payload);
        }
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet, so it has decided nothing.');
        }

        return $this->reaction;
    }

    public function isComplete(): bool
    {
        return $this->state->isComplete();
    }

    public function state(): PaymentCollectionState
    {
        return $this->state;
    }

    /**
     * Begin following this collection. Only a mandate payment concerns this saga: the other
     * families never reach `Submitted` at all — the instant and recurring lifecycles go
     * straight to `Captured`, and auth-capture is {@see AuthCaptureProcess}'s. And only a
     * payment that funds an order, because a payment funding none has no obligation to
     * allocate against.
     */
    private function start(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);
        $order = $initiated->orderId->unwrapOr(null);

        if (
            $this->state->isStarted()
            || $payment === null
            || !$order instanceof OrderId
            || $initiated->family !== MethodFamily::Mandate
        ) {
            return;
        }

        $this->state = $this->state->initiated($payment, $order, $initiated->amount);
    }

    /** The collection is with the scheme. Start the clock on hearing back about it. */
    private function submit(ProcessInput $input, PaymentSubmitted $submitted): void
    {
        // A redelivered submission must not re-arm the window: that would push the
        // expectation out by the whole duration every time the message was re-consumed.
        //
        // Guarded on the submission reference, NOT on the deadline. The deadline is *released* when
        // it fires (`deadlinePassed()`), so after an overdue escalation it is `None` again — and a
        // redelivery would then re-arm the very window that already fired, under the same derived
        // id, producing a second overdue notification under a new effect key that idempotency does
        // not absorb. The reference is set once and never cleared, which is what a redelivery guard
        // needs. This mirrors how auth/capture guards on `authorization`.
        if (
            PaymentCollectionRouting::addressedPayment($input) === null
            || !$this->collecting()
            || $this->state->authorization->isSome()
        ) {
            return;
        }

        $deadline = DeadlineId::fromString($input->derivedIdentity('confirmation-window'));

        $this->state = $this->state->submitted($submitted->reference)->awaitingDeadline($deadline);
        $this->reaction = $this->reaction()->withScheduledDeadline(
            $deadline,
            $input->recordedAt()->plus($this->confirmationWindow),
        );
    }

    /**
     * The scheme took the money. Allocate it exactly as any captured payment is allocated,
     * and close inbound — a mandate collection confirms once and once only, so nothing
     * further can arrive on it.
     *
     * When the read side does not answer for the order, the money has still arrived, so it is
     * raised as {@see CollectionUnallocated} rather than dropped. Nothing is closed: the
     * collection waits for a redelivery the read side can answer. It does not throw, because
     * an unanswered fact is not broken wiring and a saga must tolerate redelivery.
     */
    private function confirm(ProcessInput $input, PaymentConfirmed $confirmed): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);

        if (
            $payment === null
            || !$this->collecting()
            // Dispatch is at-least-once, and a gateway can resend a confirmation webhook. The
            // gateway's own event id is what makes the second delivery cost nothing.
            || $this->state->hasCollected($confirmed->gatewayEventId)
        ) {
            return;
        }

        $target = PaymentCollectionAccounting::target($input, $this->requires($input->message))->unwrapOr(null);

        if ($target === null) {
            $this->reaction = $this->reaction()->withNotification(
                new CollectionUnallocated(
                    $payment,
                    $this->state->order->expect('a started process always knows its order'),
                    $confirmed->amount,
                    $input->recordedAt(),
                ),
            );

            return;
        }

        $this->reaction = $this->reaction()->withCommand(
            $target->allocation,
            PaymentCollectionAccounting::allocate($target, $payment, $confirmed->amount),
        );
        $this->state = $this->state->collecting($confirmed->gatewayEventId, $target->allocation, $confirmed->amount);

        $this->closeInbound();
    }

    /**
     * The scheme rejected the collection before it ever confirmed, so no money moved and
     * there is nothing to compensate — the mandate lifecycle only reaches `Failed` from
     * `Submitted`. What is left is to stop waiting and ask for another way to pay.
     */
    private function fail(ProcessInput $input): void
    {
        if (PaymentCollectionRouting::addressedPayment($input) === null || !$this->collecting()) {
            return;
        }

        $order = $this->state->order->expect('a started process always knows its order');

        $this->state->expected->inspect(function (Money $amount) use ($input, $order): void {
            $this->reaction = $this->reaction()->withNotification(
                new FallbackPaymentMethodRequested($order, $amount, $input->recordedAt()),
            );
        });

        $this->closeInbound();
    }

    /**
     * The confirmation window ran out. Accepted only for the deadline this process
     * currently holds — cancellation races with firing and delivery is at-least-once, so a
     * stale or duplicate firing must escalate nothing.
     *
     * The flow deliberately stays open: an elapsed window is not a failure, and closing
     * here would leave a later confirmation with nothing to allocate it to.
     */
    private function escalate(ProcessInput $input, DeadlineFired $fired): void
    {
        $held = $this->state->deadline->unwrapOr(null);

        if (!$held instanceof DeadlineId || !$held->equals($fired->deadline)) {
            return;
        }

        $payment = $this->state->payment->expect('a process holding a window has seen its payment');
        $order = $this->state->order->expect('a started process always knows its order');

        $this->state->expected->inspect(function (Money $amount) use ($payment, $order, $fired): void {
            $this->reaction = $this->reaction()->withNotification(
                new DirectDebitConfirmationOverdue($payment, $order, $amount, $fired->firedAt),
            );
        });

        // Released rather than cancelled: it has already fired, and it must not fire again.
        $this->state = $this->state->deadlinePassed();
    }

    /** Withdraw the armed window, if any, and stop expecting money. */
    private function closeInbound(): void
    {
        $this->state->deadline->inspect(function (DeadlineId $deadline): void {
            $this->reaction = $this->reaction()->withCancelledDeadline($deadline);
        });

        $this->state = $this->state->closed();
    }

    /**
     * True while this process is following a live collection: everything it does needs both
     * an identified payment and an inbound side that is still open.
     */
    private function collecting(): bool
    {
        return $this->state->isStarted() && !$this->state->isClosed();
    }
}
