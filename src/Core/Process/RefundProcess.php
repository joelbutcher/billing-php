<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\PendingRefund;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\Notification\RefundOutcomeOverdue;
use JoelButcher\Billing\Core\Process\Notification\RefundReversalSettled;
use JoelButcher\Billing\Core\Process\Notification\RefundSettled;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use LogicException;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that follows every refund raised against one payment's charge: it waits for the
 * payout, reverses that much of the charge's allocation, and raises {@see RefundSettled} once
 * the Allocation stream confirms the reversal.
 *
 * It is scoped by payment, not by refund, because `billing.payment.initiated` is the only fact that links
 * a charge to the order it funded; see {@see RefundCoordinationState}. A reversal is bounded by
 * what that charge still has allocated, so a card refund can never reverse a deposit paid some
 * other way.
 *
 * Each refund gets a window. If no outcome arrives in time, {@see RefundOutcomeOverdue} tells the
 * consumer; the saga concludes nothing on its own. On the balance route nothing in the core moves
 * a refund out of `Requested`: your code credits the balance and then calls `succeed()` or
 * `fail()` on the refund itself, and the window is what notices if it never does.
 *
 * A provider can also fail a refund after it succeeded (`billing.refund.reversed`). The money is
 * back with the merchant, so once the refund's own allocation reversal has settled the saga
 * offers what it took out back to the order with a caused `AllocateFunding`, and raises
 * {@see RefundReversalSettled} when the stream has accounted for it. A reversal that arrives
 * before then is remembered and acted on as soon as the refund settles. If the order was paid
 * another way in the meantime, the stream records the surplus as an overpayment.
 *
 * It never completes. A charge can be refunded again for as long as any of it remains
 * refundable, and the record of refunds already seen is what makes redelivery safe.
 */
final class RefundProcess implements ProcessManager
{
    private RefundCoordinationState $state;

    private ?ProcessReaction $reaction = null;

    /**
     * @param Duration $gatewayWindow how long a refund may sit unresolved before an operator is
     *                                told nothing has come back — on the gateway route, no answer
     *                                from the provider; on the balance route, no confirmation
     *                                that the consumer settled the internal credit
     */
    public function __construct(
        private readonly Duration $gatewayWindow,
        ?RefundCoordinationState $state = null,
    ) {
        if (!$gatewayWindow->isPositive()) {
            throw new DomainException('A gateway window must be strictly positive.');
        }

        $this->state = $state ?? RefundCoordinationState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('refund_coordination');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            RefundRequested::class => MessageHeaders::CORRELATION_ID,
            RefundSucceeded::class => MessageHeaders::CORRELATION_ID,
            RefundFailed::class => MessageHeaders::CORRELATION_ID,
            AllocationReversed::class => MessageHeaders::CORRELATION_ID,
            DeadlineFired::class => MessageHeaders::CORRELATION_ID,
            RefundReversed::class => MessageHeaders::CORRELATION_ID,
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /**
     * Scoped by **payment**, because that is the only identity a refund and the order it
     * concerns have in common — see {@see RefundCoordinationState}.
     *
     * `billing.refund.requested` names its charge, so it can be routed to the right payment directly.
     * The later Refund facts carry no charge reference at all (`billing.refund.succeeded` is a
     * transaction id and an instant), so they reach every instance in the workflow and each
     * one checks whether the Refund stream is one it is following.
     */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        if ($payload instanceof RefundRequested) {
            return ProcessRoute::scopes($payload->charge->payment->value);
        }

        if ($payload instanceof PaymentInitiated) {
            return PaymentCollectionRouting::toPayment($message);
        }

        $broadcast =
            $payload instanceof RefundSucceeded
            || $payload instanceof RefundFailed
            || $payload instanceof AllocationReversed
            || $payload instanceof DeadlineFired
            || $payload instanceof RefundReversed
            || $payload instanceof AllocationRecorded
            || $payload instanceof AllocationOverpaymentDetected;

        return $broadcast ? ProcessRoute::everyScopeInWorkflow() : ProcessRoute::none();
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        $payload = $message->payload();

        // The message that supplies the missing prerequisite has to bring the facts with it, because
        // a buffered payout is resumed while handling it and a handler cannot ask for anything of its
        // own. Both halves of the question are in this message: the order is in the payload, and the
        // payment is the stream it was recorded on.
        if ($payload instanceof PaymentInitiated) {
            return $this->state->awaitingReversal() === [] ? None() : self::boundFor($message, $payload);
        }

        if (!$payload instanceof RefundSucceeded) {
            return None();
        }

        // The PER-SOURCE bound: what the original charge still has allocated. The obligation's
        // net would let a card refund reverse a deposit paid by another method entirely.
        return $this->state->payment->andThen(fn(
            PaymentId $payment,
        ): Option => $this->state->order->map(static fn(OrderId $order): FactRequest => FactRequest::allocatedBy(
            CapturedPaymentSource::of($payment)->key(),
            $order,
        )));
    }

    /**
     * The per-source bound, read straight off a `billing.payment.initiated` message rather than off state —
     * which is exactly what makes it available on the one message that has yet to update state.
     *
     * @return Option<FactRequest>
     */
    private static function boundFor(Message $message, PaymentInitiated $initiated): Option
    {
        $payment = $message->aggregateRootId();

        if (!$payment instanceof PaymentId) {
            return None();
        }

        return $initiated->orderId->map(static fn(OrderId $order): FactRequest => FactRequest::allocatedBy(
            CapturedPaymentSource::of($payment)->key(),
            $order,
        ));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof PaymentInitiated) {
            $this->watch($input, $payload);
        } elseif ($payload instanceof RefundRequested) {
            $this->request($input, $payload);
        } elseif ($payload instanceof RefundSucceeded) {
            $this->compensate($input, $payload);
        } elseif ($payload instanceof RefundFailed) {
            $this->fail($input);
        } elseif ($payload instanceof AllocationReversed) {
            $this->acknowledge($input, $payload);
        } elseif ($payload instanceof DeadlineFired) {
            $this->escalate($input, $payload);
        } elseif ($payload instanceof RefundReversed) {
            $this->providerReversed($input, $payload);
        } elseif ($payload instanceof AllocationRecorded || $payload instanceof AllocationOverpaymentDetected) {
            $this->acknowledgeRestoration($input, $payload);
        }
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet, so it has decided nothing.');
        }

        return $this->reaction;
    }

    /**
     * Always false: discarding the record of refunds already seen would let a redelivered
     * payout reverse twice.
     */
    public function isComplete(): bool
    {
        return false;
    }

    public function state(): RefundCoordinationState
    {
        return $this->state;
    }

    /**
     * Learn which payment this is and what order it funded. Without this a refund has nothing
     * to bound a reversal against, which is exactly why the saga is scoped to the payment.
     */
    private function watch(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);
        $order = $initiated->orderId->unwrapOr(null);

        if ($payment === null || !$order instanceof OrderId) {
            return;
        }

        // Identity is learned once — a redelivered initiation must not re-open the saga.
        if (!$this->state->isStarted()) {
            $this->state = $this->state->watching($payment, $order);
        }

        // The prerequisite has landed, so anything that was waiting on it runs now. Waiting for the
        // payout to be delivered again instead would be a bet on redelivery that at-least-once does
        // not cover: it promises one delivery, not another one after the world has changed.
        //
        // This runs even when the saga was ALREADY started, because a payout is buffered on two
        // distinct causes: the payment being unknown, and the bound being unanswerable. Only the
        // first implies `!isStarted()`. Gating the resume on it would strand the second for good:
        // the refund settled with the customer while its allocation was never reversed, with the
        // gateway window already stood down so nothing could ever raise the alarm.
        $this->resumeBufferedPayouts($input, $payment);
    }

    /**
     * Command the reversal for every payout that arrived before its prerequisite.
     *
     * The facts were resolved for this message, so all the buffered refunds share one target — by
     * construction they are all against the same charge and the same obligation.
     */
    private function resumeBufferedPayouts(ProcessInput $input, PaymentId $payment): void
    {
        // Nothing buffered needs no guard of its own: requires() asks for no bound unless a payout
        // is awaiting its reversal, so the facts answer nothing and the target below is absent.
        $buffered = $this->state->awaitingReversal();
        $target = PaymentCollectionAccounting::target($input, $this->requires($input->message))->unwrapOr(null);

        if (!$target instanceof ObligationTarget) {
            return;
        }

        // A ROLLING bound. Each buffered payout must be reversed out of what is left after the ones
        // before it, not out of the same full figure: three 30.00 refunds against a 50.00 remaining
        // allocation would otherwise each command 30.00 and collectively reverse 90.00 — money the
        // charge never had allocated. Allocation would reject the surplus, but the saga would have
        // recorded expectations no fact can ever satisfy and would wait on them for ever.
        $remaining = $target;

        foreach ($buffered as $refund) {
            $remaining = $this->reverse(
                $refund,
                $remaining,
                $payment,
                $refund->paidOutAt->expect('a buffered payout always records when the gateway paid it'),
            );
        }
    }

    /**
     * A refund has been approved against this payment's charge. Start following it, and start
     * the clock on the gateway answering.
     */
    private function request(ProcessInput $input, RefundRequested $requested): void
    {
        $refund = $input->message->aggregateRootId();
        $scope = $input->scope()->unwrapOr(null);

        // Checked against the SCOPE, not against state. `billing.refund.requested` is cross-stream and
        // dispatch is unordered, so it can easily arrive before `billing.payment.initiated`; requiring the
        // payment fact first would discard the refund permanently — a refund the customer has been
        // promised, silently lost. The scope is the payment this instance is for, so it answers
        // "is this charge mine?" just as well and is available immediately.
        if (
            !$refund instanceof RefundId
            || $scope === null
            || $requested->charge->payment->value !== $scope
            // Dispatch is at-least-once, so a redelivered request must not re-arm the window,
            // which would push the expectation out by the whole duration each time.
            || $this->state->tracks($refund)
        ) {
            return;
        }

        $pending = PendingRefund::of($refund, $requested->amount);

        // Every route gets a window, because every route has an answer this saga is waiting
        // for: the gateway's answer on the gateway route, and on the balance route the consumer's
        // own succeed()/fail() call on the refund, since nothing in the core drives a balance
        // refund out of Requested. Without a window, a consumer that credits the balance and never
        // calls succeed(), or whose handler dies in between, would leave the refund parked in
        // Requested with its allocation never reversed and nothing to raise the alarm. The purpose
        // strings differ only so the two windows stay distinguishable in derivedIdentity();
        // escalate() reacts identically either way, because both routes leave this saga holding a
        // refund it cannot account for.
        $purpose = $requested->route->destination === RefundDestination::Gateway
            ? 'refund-gateway-window'
            : 'refund-balance-window';
        $deadline = DeadlineId::fromString($input->derivedIdentity($purpose));
        $pending = $pending->awaitingDeadline($deadline);
        $this->reaction = $this->reaction()->withScheduledDeadline(
            $deadline,
            $input->recordedAt()->plus($this->gatewayWindow),
        );

        $this->state = $this->state->with($pending);
    }

    /**
     * The gateway paid the refund out. Reverse that much of what the original charge
     * allocated, bounded by what it still has allocated there.
     */
    private function compensate(ProcessInput $input, RefundSucceeded $succeeded): void
    {
        $refund = $this->addressedRefund($input);

        if ($refund === null || !$refund->isPending()) {
            return;
        }

        $payment = $this->state->payment->unwrapOr(null);

        // The payout is a fact whatever else is known, so it is recorded even when it cannot be acted
        // on yet. `billing.payment.initiated` is on another stream and may arrive later; dropping the payout
        // until then would lose it outright, because nothing guarantees a second delivery once the
        // prerequisite finally shows up. Same for a bound the read side could not yet answer.
        $target = $payment instanceof PaymentId
            ? PaymentCollectionAccounting::target($input, $this->requires($input->message))->unwrapOr(null)
            : null;

        if (!$payment instanceof PaymentId || !$target instanceof ObligationTarget) {
            // The gateway has answered, so the window it was under is finished with — leaving it armed
            // would fire a "no answer came back" alert about a refund that has already been paid out.
            $this->standDown($refund);
            $this->state = $this->state->with($refund->paidOut($succeeded->occurredAt)->withoutDeadline());

            return;
        }

        $this->reverse($refund, $target, $payment, $succeeded->occurredAt);
    }

    /**
     * Take the refunded money back out of the allocation the original charge made.
     *
     * Shared by the ordinary path and the resumed one, so a payout that had to wait for its
     * prerequisite is compensated on exactly the same terms as one that did not.
     */
    private function reverse(
        PendingRefund $refund,
        ObligationTarget $target,
        PaymentId $payment,
        Instant $paidOutAt,
    ): ObligationTarget {
        $this->standDown($refund);

        // Both guards matter. A charge with nothing left allocated — already charged back, or
        // already refunded down to zero — has nothing to give back, and a non-positive payout is
        // a malformed fact; handing either to the shared plan would throw `DomainException`
        // inside a message consumer, wedging the process on an event it can never handle.
        if (!$target->amount->isPositive() || !$refund->requested->isPositive()) {
            // Settled with the whole request as the shortfall: the gateway paid it out, and nothing
            // was left allocated for it to come out of. RefundSettled::shortfall() carries that.
            $settled = $refund->nothingToReverse($refund->requested, $paidOutAt);
            $this->state = $this->state->with($settled);
            $this->announceSettlement($settled);
            $this->restoreIfReversed($settled);

            return $target;
        }

        $reversing = $refund->requested->isGreaterThan($target->amount) ? $target->amount : $refund->requested;

        // One order means one command, and the shared compensation plan is what keeps a refund,
        // a chargeback and a lender clawback unwinding an allocation identically.
        // Named, because a reversal fact cannot say who asked for it. A chargeback on this same charge
        // reverses the same source against the same obligation, and two equal refunds of one charge are
        // indistinguishable from each other — so one movement could acknowledge the wrong flow, or two
        // flows at once. Derived from the refund's own identity: one refund, one reversal, and stable
        // whichever message ends up commanding it (a fresh payout, or a buffered one being resumed).
        $causation = "{$refund->refund->value}#refund-reversal";

        foreach (FundingCompensation::plan(CapturedPaymentSource::of($payment), $reversing, $target) as $command) {
            $this->reaction = $this->reaction()->withCausedCommand($target->allocation, $command, $causation);
            $this->state = $this->state->with($refund->reversing(
                $target->allocation,
                // The movement remembers the EXACT obligation and amount commanded, because that
                // is what a reversal fact has to match.
                PendingMovement::of($target->order, $command->obligation, $command->amount),
                $reversing,
                $paidOutAt,
                $causation,
            ));
        }

        return new ObligationTarget($target->allocation, $target->order, $target->amount->minus($reversing));
    }

    /**
     * The gateway refused the refund. No money left the business, so there is nothing to
     * compensate — only a window to stand down.
     */
    private function fail(ProcessInput $input): void
    {
        $refund = $this->addressedRefund($input);

        if ($refund === null || !$refund->isPending()) {
            return;
        }

        $this->standDown($refund);
        $this->state = $this->state->with($refund->failed());
    }

    /**
     * Acknowledge a reversal against the first outstanding refund whose commanded
     * `(obligation, amount)` it reproduces exactly.
     *
     * Source and stream are not enough: this payment can be reversed against the same stream
     * by a chargeback, or by another refund, and either would otherwise tick off a command it
     * has nothing to do with. Where two refunds are genuinely indistinguishable — same
     * obligation, same amount — the choice between them is immaterial, because settling either
     * yields the same totals.
     */
    private function acknowledge(ProcessInput $input, AllocationReversed $reversed): void
    {
        $stream = $input->message->aggregateRootId();
        $payment = $this->state->payment->unwrapOr(null);

        if (
            !$stream instanceof AllocationId
            || !$payment instanceof PaymentId
            || !$reversed->source->equals(CapturedPaymentSource::of($payment))
        ) {
            return;
        }

        $event = $input->eventId();

        // Process-wide, and BEFORE any candidate is considered. A per-refund check would let a
        // redelivered reversal fall through to the next equal-amount refund and settle it on money
        // that only moved once — see RefundCoordinationState::accounted().
        if ($this->state->hasAccountedFor($event)) {
            return;
        }

        // Recorded on FIRST sight, not on a successful match. A reversal that finds no candidate —
        // it arrived before its own refund began reversing, or it belongs to a chargeback on the same
        // charge — is still a fact this process has now seen once. Recording it only when it matched
        // would leave it eligible to be "first delivered" again later, when some newly-reversing
        // refund of the same amount would take it for its own acknowledgement.
        $this->state = $this->state->accounted($event);

        $causation = self::causationOf($input);

        // Gated on CAUSATION, which names exactly one refund's reversal. A chargeback's reversal of
        // this same charge, and the other of two equal refunds, are otherwise identical facts. A
        // reversal this saga did not cause is remembered (above) but folds NOTHING — the safe
        // failure being a stall, never a movement compensated twice. Causation is derived from the
        // refund's own id, so at most one candidate can ever match.
        $candidate = Iter\search($this->state->reversing(), static function (PendingRefund $candidate) use (
            $causation,
            $stream,
            $reversed,
        ): bool {
            $movement = $candidate->movement->expect('a reversing refund always holds its movement');
            $held = $candidate->allocation->expect('a reversing refund always knows its stream');

            return (
                $candidate->isCausedBy($causation)
                && $held->equals($stream)
                && $movement->matchesExactly($reversed->obligation, $reversed->amount)
            );
        });

        if ($candidate === null) {
            return;
        }

        // Settled by construction: the fact matched the commanded amount exactly, so folding it
        // in accounts for the whole movement.
        $accounted = $candidate->account(static fn(PendingMovement $pending): PendingMovement => $pending->record(
            $event,
            $reversed->obligation,
            $reversed->amount,
        ));
        $this->state = $this->state->with($accounted);
        $this->announceSettlement($accounted);
        $this->restoreIfReversed($accounted);
    }

    /**
     * The provider failed a refund it had reported as succeeded, so the money is back with the
     * merchant. Remembered on the refund, and acted on now if its allocation reversal has
     * settled; otherwise {@see self::restoreIfReversed()} acts on it when it does. A redelivered
     * reversal changes nothing.
     */
    private function providerReversed(ProcessInput $input, RefundReversed $reversed): void
    {
        $refund = $this->addressedRefund($input);

        if ($refund === null || $refund->isReversedByProvider()) {
            return;
        }

        $remembered = $refund->reversedByProvider($reversed->reversedAt);
        $this->state = $this->state->with($remembered);
        $this->restoreIfReversed($remembered);
    }

    /**
     * Give back what a provider-reversed refund took out of the allocation, once its own reversal
     * has settled.
     *
     * The amount is what this saga reversed, not what was refunded: a refund whose reversal found
     * less allocated took out less, and puts back only that. One that took out nothing is reversed
     * at once. The offer is caused, so its facts can be told apart from the original capture's,
     * which come from the same source to the same obligation; and the causation is derived from the
     * refund alone, so it is the same whichever message commands it.
     */
    private function restoreIfReversed(PendingRefund $refund): void
    {
        if (!$refund->awaitsRestoration()) {
            return;
        }

        $amount = $refund->reversed->expect('a settled refund records what it reversed');

        if (!$amount->isPositive()) {
            $this->state = $this->state->with($refund->reversedWithNothingToRestore());
            $this->announceReversal($refund, $amount, $amount);

            return;
        }

        $payment = $this->state->payment->expect('a settled refund was reversed against a known payment');
        $order = $this->state->order->expect('a started process always knows its order');
        $allocation = $refund->allocation->expect('a refund that reversed something knows its stream');

        $this->reaction = $this->reaction()->withCausedCommand(
            $allocation,
            new AllocateFunding(
                $allocation,
                CapturedPaymentSource::of($payment),
                $amount,
                FundingCapacity::exactly($amount),
            ),
            self::restorationCausation($refund),
        );
        $this->state = $this->state->with($refund->restoring(PendingMovement::of(
            $order,
            ObligationRef::forOrder($order),
            $amount,
        )));
    }

    /**
     * What the stream did with a restoration: recorded against the order, or spilled as an
     * overpayment because the order no longer had room. Gated on the stream the refund reversed,
     * this payment as the source and the restoration's own causation, so the original capture's
     * facts and anyone else's fold nothing. Each fact counts once.
     */
    private function acknowledgeRestoration(
        ProcessInput $input,
        AllocationRecorded|AllocationOverpaymentDetected $fact,
    ): void {
        $stream = $input->message->aggregateRootId();
        $payment = $this->state->payment->unwrapOr(null);

        if (
            !$stream instanceof AllocationId
            || !$payment instanceof PaymentId
            || !$fact->source->equals(CapturedPaymentSource::of($payment))
        ) {
            return;
        }

        $causation = self::causationOf($input);

        $candidate = Iter\search(
            $this->state->refunds,
            static fn(PendingRefund $candidate): bool => (
                $candidate->isRestoring()
                && self::restorationCausation($candidate) === $causation
                && $candidate->allocation->isSomeAnd(static fn(AllocationId $held): bool => $held->equals($stream))
            ),
        );

        if ($candidate === null) {
            return;
        }

        $event = $input->eventId();
        $accounted = $candidate->accountRestoration(static fn(PendingMovement $movement): PendingMovement => $fact
            instanceof AllocationRecorded
                ? $movement->record($event, $fact->obligation, $fact->amount)
                : $movement->spill($event, $fact->excess));
        $this->state = $this->state->with($accounted);

        if ($accounted->isReversed()) {
            $restoration = $accounted->restoration->expect('a restored refund holds its restoration');
            $this->announceReversal($accounted, $restoration->recorded, $restoration->excess);
        }
    }

    /**
     * The identity a refund's restoration facts must carry back. One refund, one restoration.
     *
     * @return non-empty-string
     */
    private static function restorationCausation(PendingRefund $refund): string
    {
        return "{$refund->refund->value}#refund-restoration";
    }

    private function announceReversal(PendingRefund $refund, Money $restored, Money $excess): void
    {
        $this->reaction = $this->reaction()->withNotification(
            new RefundReversalSettled(
                $refund->refund,
                $this->state->order->expect('a started process always knows its order'),
                $refund->requested,
                $restored,
                $excess,
                $refund->reversedAt->expect('a reversed refund records when the provider reversed it'),
            ),
        );
    }

    /**
     * A refund's window ran out. Accepted only for a deadline one of this saga's refunds
     * currently holds. On the gateway route this concludes nothing — only the gateway knows
     * whether the money left. On the balance route it concludes more: the core is authoritative
     * for internal credit, so an overdue balance refund is not an unknown outcome, it is a
     * missing one — the consumer never called `succeed()` or `fail()`. Either way the saga
     * itself decides nothing further here; it only tells the consumer.
     */
    private function escalate(ProcessInput $input, DeadlineFired $fired): void
    {
        // Each window's id is derived from the request that armed it, so at most one refund holds it.
        $refund = Iter\search(
            $this->state->refunds,
            static fn(
                PendingRefund $refund,
            ): bool => $refund->deadline->isSomeAnd(static fn(
                DeadlineId $held,
            ): bool => $held->equals($fired->deadline)),
        );

        if ($refund === null) {
            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new RefundOutcomeOverdue($refund->refund, $fired->firedAt),
        );
        // Released rather than cancelled: it has already fired, and it must not fire again.
        $this->state = $this->state->with($refund->withoutDeadline());
    }

    /**
     * The causation the envelope carries, if any.
     *
     * A missing or malformed header is simply "no causation" — the ordinary shape of every fact this
     * saga did not cause.
     */
    private static function causationOf(ProcessInput $input): ?string
    {
        $causation = $input->message->header(MessageHeaders::CAUSATION_ID);

        return is_string($causation) && $causation !== '' ? $causation : null;
    }

    /** Withdraw a refund's gateway window: the gateway has answered. */
    private function standDown(PendingRefund $refund): void
    {
        $refund->deadline->inspect(function (DeadlineId $deadline): void {
            $this->reaction = $this->reaction()->withCancelledDeadline($deadline);
        });
    }

    /**
     * Tell the consumer the refund is really done.
     *
     * Called only with a refund that has just reached `Settled` — either because the stream
     * accounted for the exact reversal commanded, or because there was nothing left to reverse. A
     * guard here would be unreachable, and unreachable code reads as a case that can happen.
     */
    private function announceSettlement(PendingRefund $settled): void
    {
        $this->reaction = $this->reaction()->withNotification(
            new RefundSettled(
                $settled->refund,
                $this->state->order->expect('a started process always knows its order'),
                $settled->requested,
                $settled->reversed->expect('a settled refund records what it reversed'),
                $settled->paidOutAt->expect('a settled refund records when the gateway paid it out'),
            ),
        );
    }

    /**
     * The refund this Refund-stream event is for, when it is one this saga follows. `null`
     * means the message is not ours — broadcast fan-out makes that a real case, and acting on
     * it would reverse an allocation on behalf of some other charge.
     */
    private function addressedRefund(ProcessInput $input): ?PendingRefund
    {
        $refund = $input->message->aggregateRootId();

        if (!$refund instanceof RefundId) {
            return null;
        }

        return $this->state->refund($refund)->unwrapOr(null);
    }
}
