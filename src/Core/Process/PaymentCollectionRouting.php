<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;

/**
 * Where a payment-shaped message has to be delivered, and whether it really belongs to
 * the process it reached.
 *
 * Every saga that follows a Payment scopes its state by payment id rather than by the
 * order: an order may be paid by more than one payment (a split across cards, a retry
 * after a failure, a deposit plus a remainder), and each of those has its own window, its
 * own capture and its own dispute. A process scoped to the order would merge them and
 * would, for instance, void an authorization because a *different* payment failed.
 *
 * Shared by all four payment sagas — the two collection flows and the two compensation
 * flows — so their routing and their identity checks cannot drift apart. Routing a
 * superset of events is harmless: a saga's {@see \JoelButcher\Billing\Contracts\Process\ProcessManager::correlateBy()}
 * is what decides which types reach it at all, and this only says *where* they go once
 * they do.
 */
final class PaymentCollectionRouting
{
    /**
     * A payment's own facts address exactly that payment's process. Events that name no
     * payment — an order cancellation, an Allocation fact, a deadline firing — cannot say
     * which instance they are for without a projection, so they reach every instance in the
     * workflow and each one verifies for itself that the event concerns it.
     */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        if (self::isPaymentFact($payload)) {
            return self::toPayment($message);
        }

        $broadcast =
            $payload instanceof OrderCancelled
            || $payload instanceof AllocationRecorded
            || $payload instanceof AllocationOverpaymentDetected
            || $payload instanceof AllocationReversed
            || $payload instanceof DeadlineFired;

        return $broadcast ? ProcessRoute::everyScopeInWorkflow() : ProcessRoute::none();
    }

    /**
     * The one instance scoped to the payment this message was recorded on. A payment fact
     * recorded on some other kind of stream is a wiring fault that must reach nothing,
     * rather than being broadcast to every payment in the workflow.
     */
    public static function toPayment(Message $message): ProcessRoute
    {
        $payment = $message->aggregateRootId();

        return $payment instanceof PaymentId ? ProcessRoute::scopes($payment->value) : ProcessRoute::none();
    }

    /**
     * The payment this event is for, when it really is this process's payment — the scope
     * from the state key and the stream the event was recorded on must agree.
     *
     * `null` means the message is not ours. Broadcast fan-out and redelivery both make that
     * a real case, and acting on it would command someone else's payment.
     */
    public static function addressedPayment(ProcessInput $input): ?PaymentId
    {
        $scope = $input->scope()->unwrapOr(null);
        $addressed = $input->message->aggregateRootId();

        if ($scope === null || !$addressed instanceof PaymentId || !$addressed->equals(PaymentId::fromString($scope))) {
            return null;
        }

        return $addressed;
    }

    private static function isPaymentFact(object $payload): bool
    {
        return (
            $payload instanceof PaymentInitiated
            || $payload instanceof PaymentAuthorized
            || $payload instanceof PaymentSubmitted
            || $payload instanceof PaymentConfirmed
            || $payload instanceof PaymentCaptured
            || $payload instanceof PaymentVoided
            || $payload instanceof PaymentAuthorizationExpired
            || $payload instanceof PaymentFailed
            || $payload instanceof PaymentDisputed
            || $payload instanceof PaymentDisputeResolved
        );
    }
}
