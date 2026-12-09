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
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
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
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that follows one authorize-then-capture payment: it arms the authorization window,
 * allocates every capture against the order the payment funds, and voids the hold if the order is
 * cancelled before anything was captured.
 *
 * One instance per payment, scoped by payment id, so a split or a retried payment on the same
 * order each has its own window. Construct it with the provider's authorization window. When the
 * window lapses with nothing captured it commands the expiry and closes, without raising
 * anything. {@see FallbackPaymentMethodRequested} is raised only for a decline, or for an expiry
 * the gateway reports while collection is still open, so the consumer can ask for another way to
 * pay; when this saga's own window lapses, the consumer hears of it from the expired payment.
 *
 * It completes once inbound is closed and Allocation has accounted for everything captured.
 */
final class AuthCaptureProcess implements ProcessManager
{
    private PaymentCollectionState $state;

    private ?ProcessReaction $reaction = null;

    /**
     * @param Duration $authorizationWindow how long an authorization may be held before it lapses —
     *                                      the provider's own window, which the consumer configures
     */
    public function __construct(
        private readonly Duration $authorizationWindow,
        ?PaymentCollectionState $state = null,
    ) {
        if (!$authorizationWindow->isPositive()) {
            throw new DomainException('An authorization window must be strictly positive.');
        }

        $this->state = $state ?? PaymentCollectionState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('auth_capture');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            PaymentAuthorized::class => MessageHeaders::CORRELATION_ID,
            PaymentCaptured::class => MessageHeaders::CORRELATION_ID,
            PaymentVoided::class => MessageHeaders::CORRELATION_ID,
            PaymentAuthorizationExpired::class => MessageHeaders::CORRELATION_ID,
            PaymentFailed::class => MessageHeaders::CORRELATION_ID,
            OrderCancelled::class => MessageHeaders::CORRELATION_ID,
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
            DeadlineFired::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /**
     * One payment is one process, scoped by payment id — an order may be paid by more than
     * one payment (a split, or a retry after a failure), and each authorization has its
     * own window.
     */
    public static function route(Message $message): ProcessRoute
    {
        return PaymentCollectionRouting::route($message);
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        if (!$message->payload() instanceof PaymentCaptured) {
            return None();
        }

        // The OUTSTANDING bound: how much of the obligation is still unfunded. A capture is
        // money IN, so a per-source figure here would plan against money already allocated.
        return $this->state->order->map(static fn(OrderId $order): FactRequest => FactRequest::outstanding($order));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof PaymentInitiated) {
            $this->start($input, $payload);
        } elseif ($payload instanceof PaymentAuthorized) {
            $this->authorize($input, $payload);
        } elseif ($payload instanceof PaymentCaptured) {
            $this->capture($input, $payload);
        } elseif ($payload instanceof PaymentFailed || $payload instanceof PaymentAuthorizationExpired) {
            $this->deadEnd($input);
        } elseif ($payload instanceof PaymentVoided) {
            // A void is deliberate: the merchant released the hold, or the order was
            // cancelled (which {@see voidForCancelledOrder()} drives). Nobody needs to be
            // asked for another card because of a decision the business just made.
            $this->close($input);
        } elseif ($payload instanceof OrderCancelled) {
            $this->voidForCancelledOrder($input);
        } elseif ($payload instanceof DeadlineFired) {
            $this->lapse($input, $payload);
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
     * Begin following this payment. Only an auth-capture payment concerns this saga, and
     * only one that funds an order — a payment funding nothing has no obligation to
     * allocate against, so there is nothing here to coordinate.
     */
    private function start(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);
        $order = $initiated->orderId->unwrapOr(null);

        if (
            $this->state->isStarted()
            || $payment === null
            || !$order instanceof OrderId
            || $initiated->family !== MethodFamily::AuthCapture
        ) {
            return;
        }

        $this->state = $this->state->initiated($payment, $order, $initiated->amount);
    }

    /**
     * The gateway is holding funds. Narrow the expectation to what it actually authorized —
     * a gateway may authorize less than was asked — and start the clock on capturing it.
     */
    private function authorize(ProcessInput $input, PaymentAuthorized $authorized): void
    {
        // A redelivered authorization must not re-arm the window: that would push the
        // deadline out by the whole duration every time the message was re-consumed.
        if (
            PaymentCollectionRouting::addressedPayment($input) === null
            || !$this->collecting()
            || $this->state->authorization->isSome()
        ) {
            return;
        }

        $deadline = DeadlineId::fromString($input->derivedIdentity('authorization-expiry'));

        $this->state = $this->state
            ->authorized($authorized->authorizedAmount, $authorized->authorization)
            ->awaitingDeadline($deadline);
        $this->reaction = $this->reaction()->withScheduledDeadline(
            $deadline,
            $input->recordedAt()->plus($this->authorizationWindow),
        );
    }

    /**
     * Money arrived. Allocate it exactly as any captured payment is allocated, and close
     * inbound once the whole authorization has been drawn down.
     */
    private function capture(ProcessInput $input, PaymentCaptured $captured): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);

        if (
            $payment === null
            || !$this->collecting()
            // Dispatch is at-least-once, and a gateway can resend a capture webhook. The
            // gateway's own event id is what makes the second delivery cost nothing.
            || $this->state->hasCollected($captured->gatewayEventId)
        ) {
            return;
        }

        $target = PaymentCollectionAccounting::target($input, $this->requires($input->message))->unwrapOr(null);

        if ($target === null) {
            return;
        }

        $this->reaction = $this->reaction()->withCommand(
            $target->allocation,
            PaymentCollectionAccounting::allocate($target, $payment, $captured->amount),
        );
        $this->state = $this->state->collecting($captured->gatewayEventId, $target->allocation, $captured->amount);

        if ($this->state->isFullyCollected()) {
            $this->closeInbound();
        }

        // A partial capture leaves the authorization live, so the window stays armed: the
        // remainder can still be captured, and can still lapse.
    }

    /**
     * A terminal payment fact — voided, expired or failed. Nothing further can come in, so
     * the timeout stands down and the saga finishes as soon as Allocation has accounted for
     * whatever did.
     */
    private function close(ProcessInput $input): void
    {
        if (PaymentCollectionRouting::addressedPayment($input) === null || !$this->collecting()) {
            return;
        }

        $this->closeInbound();
    }

    /**
     * The authorization was declined, or the gateway reported it expired while this
     * process was still collecting. An expiry this process commanded itself arrives
     * after {@see lapse()} has closed the flow, so it raises nothing here.
     * No money was ever taken and none is coming, so this is a collection dead end
     * and the customer needs another way to pay — the same hook a failed direct
     * debit fires, for the same reason.
     *
     * {@see collecting()} is what makes it fire once: {@see close()} shuts the
     * inbound side, so a redelivered decline finds the flow closed and asks again
     * for nothing.
     */
    private function deadEnd(ProcessInput $input): void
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

        $this->close($input);
    }

    /**
     * The order was cancelled, so held funds should be released now rather than left to
     * time out. A void is legal only while nothing has been captured — money already taken
     * is undone by a refund, and commanding a void there would be rejected.
     */
    private function voidForCancelledOrder(ProcessInput $input): void
    {
        $order = $input->message->aggregateRootId();
        $ours = $this->state->order->unwrapOr(null);

        if (!$order instanceof OrderId || !$ours instanceof OrderId || !$ours->equals($order) || !$this->collecting()) {
            return;
        }

        $authorization = $this->state->authorization->unwrapOr(null);

        if ($authorization instanceof ExternalRef && $this->state->hasCollectedNothing()) {
            $this->reaction = $this->reaction()->withCommand(
                $this->state->payment->expect('a started process always knows its payment'),
                new VoidAuthorization($authorization),
            );
        }

        $this->closeInbound();
    }

    /**
     * The authorization window came due. Accepted only for the deadline this process
     * currently holds — cancellation races with firing, cancellation at the port may be
     * best-effort, and delivery is at-least-once, so a stale or duplicate firing must
     * expire nothing.
     *
     * Expiry is commanded only when nothing was captured: a partially-captured
     * authorization has left `Authorized` for good, and its remainder lapses at the gateway
     * with no fact for the core to record.
     */
    private function lapse(ProcessInput $input, DeadlineFired $fired): void
    {
        $held = $this->state->deadline->unwrapOr(null);

        if (!$held instanceof DeadlineId || !$held->equals($fired->deadline)) {
            return;
        }

        if (!$this->state->hasCollectedNothing()) {
            // Something was captured, so the authorization has left `Authorized` for good and
            // `ExpireAuthorization` would be rejected. Crucially the process does not close:
            // the lifecycle still permits `Captured → Captured`, so a slice captured after the
            // window elapsed is a real event that must still be allocated. Closing here — as the
            // symmetry with the expiry branch tempts you to — would silently drop that money.
            // Only the timeout is released, because it has fired and must not fire again.
            $this->state = $this->state->deadlinePassed();

            return;
        }

        $this->reaction = $this->reaction()->withCommand(
            $this->state->payment->expect('a process holding a deadline has seen its payment'),
            new ExpireAuthorization($fired->firedAt),
        );
        // Released rather than cancelled: it has already fired. Nothing can be captured against an
        // expired authorization, so inbound really is closed.
        $this->state = $this->state->deadlinePassed()->closed();
    }

    /** Withdraw the armed timeout, if any, and stop expecting money. */
    private function closeInbound(): void
    {
        $this->state->deadline->inspect(function (DeadlineId $deadline): void {
            $this->reaction = $this->reaction()->withCancelledDeadline($deadline);
        });

        $this->state = $this->state->closed();
    }

    /**
     * True while this process is following a live payment: everything it does needs both an
     * identified payment and an inbound side that is still open.
     */
    private function collecting(): bool
    {
        return $this->state->isStarted() && !$this->state->isClosed();
    }
}
