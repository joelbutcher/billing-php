<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Duration;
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
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\Notification\ChargebackEvidenceDue;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\PaymentDisputeClosed;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that follows disputes on one payment. When the scheme takes money back it reverses
 * that much of what the payment allocated and raises {@see PaymentChargedBack}; when the dispute
 * is resolved it puts the money back on a win and raises {@see PaymentDisputeClosed} either way.
 *
 * One instance per payment, scoped by payment id. A reversal is bounded by what this payment
 * allocated, never by the obligation's total, so one card's chargeback cannot reverse a deposit
 * paid some other way. The evidence window it arms only produces {@see ChargebackEvidenceDue}:
 * representment is a conversation with the gateway, and the core never concludes a dispute was
 * lost because a timer elapsed.
 *
 * Both the reversal and the restoration are matched by the causation header, so the framework
 * adapter must carry `causation_id` onto every message a command produces. Without it the saga
 * stalls with its command issued, which is the safe failure.
 */
final class ChargebackProcess implements ProcessManager
{
    private PaymentCompensationState $state;

    private ?ProcessReaction $reaction = null;

    /**
     * @param Duration $evidenceWindow how long the scheme allows for evidence — informational only,
     *                                 because representment is a gateway conversation the core has
     *                                 no part in
     */
    public function __construct(
        private readonly Duration $evidenceWindow,
        ?PaymentCompensationState $state = null,
    ) {
        if (!$evidenceWindow->isPositive()) {
            throw new DomainException('An evidence window must be strictly positive.');
        }

        $this->state = $state ?? PaymentCompensationState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('chargeback');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            PaymentDisputed::class => MessageHeaders::CORRELATION_ID,
            PaymentDisputeResolved::class => MessageHeaders::CORRELATION_ID,
            AllocationReversed::class => MessageHeaders::CORRELATION_ID,
            // A restoration is an ordinary allocation, so its acknowledgement — and any spill,
            // if the obligation has been funded some other way meanwhile — comes back as these.
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
            DeadlineFired::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /** One payment is one process, scoped by payment id. */
    public static function route(Message $message): ProcessRoute
    {
        return PaymentCollectionRouting::route($message);
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        if (!$message->payload() instanceof PaymentDisputed) {
            return None();
        }

        // The PER-SOURCE bound: what THIS payment allocated. The obligation's total net would
        // let one card's chargeback reverse a deposit paid by another method entirely.
        return $this->state->payment->andThen(fn(
            PaymentId $payment,
        ): Option => $this->state->order->map(static fn(OrderId $order): FactRequest => FactRequest::allocatedBy(
            CapturedPaymentSource::of($payment)->key(),
            $order,
        )));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $event = $input->eventId();

        // Every other guard in this saga is episode-scoped, and every one of them is cleared when an
        // episode ends so the saga can be reused. A message from an earlier episode therefore fits a
        // later one perfectly — same payment, same order, same amounts — and nothing in the payload
        // can tell them apart. The envelope's identity can, for the whole life of the process.
        if ($this->state->hasHandled($event)) {
            return;
        }

        $before = $this->state;
        $this->advance($input, $input->message->payload());

        // Recorded when the message did something, so an event this process merely ignored does not
        // bloat the record. Allocation facts additionally record themselves the moment they are
        // recognised as this payment's, even when the phase means they change nothing — that is what
        // stops the ORIGINAL capture's allocation fact, redelivered mid-restoration, from being
        // mistaken for the restoration's own acknowledgement.
        if ($this->state !== $before || !$this->reaction()->isEmpty()) {
            $this->state = $this->state->handled($event);
        }
    }

    /**
     * Route one message to the handler that owns it.
     *
     * Kept separate so that {@see self::handle()} always reaches its bookkeeping afterwards; an early
     * return in a handler cannot skip recording the message. The arms are mutually exclusive — a
     * payload is exactly one of these types — so the chain is a dispatch, not a sequence of checks.
     */
    private function advance(ProcessInput $input, object $payload): void
    {
        if ($payload instanceof PaymentInitiated) {
            $this->watch($input, $payload);
        } elseif ($payload instanceof PaymentDisputed) {
            $this->compensate($input, $payload);
        } elseif ($payload instanceof PaymentDisputeResolved) {
            $this->resolve($input, $payload);
        } elseif ($payload instanceof AllocationReversed) {
            $this->acknowledge($input, $payload);
        } elseif ($payload instanceof AllocationRecorded || $payload instanceof AllocationOverpaymentDetected) {
            $this->acknowledgeRestoration($input, $payload);
        } elseif ($payload instanceof DeadlineFired) {
            $this->evidenceDue($input, $payload);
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
     * Always false, and deliberately so on both endings.
     *
     * A dispute resolved in the merchant's favour restores the payment to the settled state it
     * was disputed from, and the Payment lifecycle lets that state be disputed again — so there
     * is no point at which no further dispute can arrive. A saga that completed on a win would
     * be torn down and would silently ignore the next episode.
     *
     * A loss is terminal for the payment, so completing there looks safe and is not: the
     * lifetime-wide record of handled messages is the only thing standing between a delayed
     * redelivery of this episode's own `billing.payment.disputed` and a phantom episode opened by a
     * fresh instance, which would command a second reversal of money already taken.
     */
    public function isComplete(): bool
    {
        return false;
    }

    public function state(): PaymentCompensationState
    {
        return $this->state;
    }

    /**
     * Learn which payment this is and what it funds. A dispute names no order, so without
     * this the saga would have nothing to bound a reversal against.
     */
    private function watch(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);
        $order = $initiated->orderId->unwrapOr(null);

        if ($this->state->isStarted() || $payment === null || !$order instanceof OrderId) {
            return;
        }

        $this->state = $this->state->watching($payment, $order);
    }

    /**
     * The scheme took the money back. Reverse what this payment allocated, bounded by what it
     * actually allocated there, and start the evidence clock.
     */
    private function compensate(ProcessInput $input, PaymentDisputed $disputed): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);

        // A redelivered dispute must not command a second reversal: the first one already
        // moved the money, and Allocation would happily reverse it twice.
        if ($payment === null || !$this->state->isStarted() || !$this->state->isWatching()) {
            return;
        }

        $targets = $this
            ->requires($input->message)
            ->andThen(static fn(FactRequest $asked): Option => $input->facts->answer($asked))
            ->unwrapOr(null);

        if ($targets === null) {
            return;
        }

        $this->armEvidenceWindow($input);

        $reversible = ObligationTargets::total($disputed->amount->getCurrency(), ...$targets);

        // Both guards matter, and neither is defensive. A payment that allocated nothing has
        // nothing to give back, and inventing a reversal would be rejected by the stream. A
        // non-positive claim is a malformed fact, and passing it to the shared plan would throw
        // `DomainException` inside a message consumer — wedging the process on an event it can
        // never handle, which is precisely what a saga must not do.
        if (!$reversible->isPositive() || !$disputed->amount->isPositive()) {
            // The dispute is still recorded: money left with no allocation to answer for it.
            $this->state = $this->state->nothingToReverse($disputed->amount, $disputed->occurredAt);
            $this->announceReversal();

            return;
        }

        $reversing = $disputed->amount->isGreaterThan($reversible) ? $reversible : $disputed->amount;
        $target = $targets[0];

        // Named for the same reason the restoration is. A refund of this charge reverses the same
        // source, against the same obligation, on the same stream — and for the same amount whenever
        // the two happen to agree. One `billing.allocation.reversed` would then acknowledge both sagas and be
        // announced twice for a single physical movement. Derived from the dispute being handled, so a
        // replay mints the same identity and two episodes never share one.
        $causation = $input->derivedIdentity('chargeback-reversal');

        foreach (FundingCompensation::plan(CapturedPaymentSource::of($payment), $reversing, ...$targets) as $command) {
            $this->reaction = $this->reaction()->withCausedCommand($target->allocation, $command, $causation);
            $this->state = $this->state->reversing(
                $disputed->amount,
                $reversing,
                $disputed->occurredAt,
                $target->allocation,
                // The movement remembers the EXACT obligation and amount commanded, because
                // that is what a reversal fact has to match.
                PendingMovement::of($target->order, $command->obligation, $command->amount),
                $causation,
            );
        }
    }

    /**
     * Acknowledge a reversal only when it is exactly the one this saga commanded.
     *
     * Stream identity and funding source are not enough. The same source can reverse against
     * the same stream more than once — a refund of the same payment, a duplicate delivery —
     * and any of those would otherwise tick off a command they have nothing to do with,
     * overstating what came back and letting the downstream business event fire early.
     */
    private function acknowledge(ProcessInput $input, AllocationReversed $reversed): void
    {
        $stream = $input->message->aggregateRootId();
        $payment = $this->state->payment->unwrapOr(null);

        // Recognised as THIS payment's reversal activity, and deliberately not narrowed to the stream
        // this saga holds — it holds none until its own reversal goes out. A refund of the same charge
        // reverses the same source against the same obligation, so its fact is first seen here while
        // the saga is still Watching; remembering it only when it MATCHED would leave it eligible to be
        // "first delivered" again later and taken for an equal chargeback reversal's acknowledgement.
        if (
            !$stream instanceof AllocationId
            || !$payment instanceof PaymentId
            || !$reversed->source->equals(CapturedPaymentSource::of($payment))
        ) {
            return;
        }

        // Dispatch is at-least-once, so the same reversal fact can arrive twice; folding by
        // event id keeps a duplicate from counting the reversal a second time.
        $event = $input->eventId();
        $this->state = $this->state->handled($event);

        $held = $this->state->allocation->unwrapOr(null);
        $movement = $this->state->movement->unwrapOr(null);

        // Gated on CAUSATION. Remembered above either way, so a redelivery is still recognised, but a
        // reversal this saga did not cause folds NOTHING — a refund's reversal of the same charge is
        // otherwise indistinguishable from a chargeback's, and one movement would be compensated twice.
        // Without the header the saga stalls with its reversal issued, which is the safe failure.
        if (
            !$this->state->isReversing()
            || !$held instanceof AllocationId
            || !$held->equals($stream)
            || !$this->state->isCausedBy(self::causationOf($input))
            || $movement === null
            || !$movement->matchesExactly($reversed->obligation, $reversed->amount)
        ) {
            return;
        }
        $this->state = $this->state->account(static fn(PendingMovement $pending): PendingMovement => $pending->record(
            $event,
            $reversed->obligation,
            $reversed->amount,
        ));

        $this->announceReversal();
        $this->concludeIfResolved($input);
    }

    /**
     * The evidence window ran out. Accepted only for the deadline this process currently
     * holds, and it changes nothing: the core holds no evidence and must not conclude that a
     * dispute was lost because a timer elapsed.
     */
    private function evidenceDue(ProcessInput $input, DeadlineFired $fired): void
    {
        $held = $this->state->deadline->unwrapOr(null);

        if (!$held instanceof DeadlineId || !$held->equals($fired->deadline)) {
            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new ChargebackEvidenceDue(
                $this->state->payment->expect('a process holding an evidence window has seen its payment'),
                $this->state->order->expect('a started process always knows its order'),
                $fired->firedAt,
            ),
        );

        // Released rather than cancelled: it has already fired, and it must not fire again.
        $this->state = $this->state->deadlinePassed();
    }

    /**
     * The scheme decided, and the decision is what says whether the money comes back.
     *
     * Nothing is announced here whichever way it went: a resolution only *authorises* the
     * conclusion, and until the Allocation stream has confirmed the reversal the saga cannot say
     * which orders the money actually left — so neither ending can be reported yet. The evidence
     * window is released either way; it is moot now.
     */
    private function resolve(ProcessInput $input, PaymentDisputeResolved $resolved): void
    {
        // A redelivered resolution must change nothing: the money has already been put back once,
        // and putting it back twice would credit the obligation with funds that never arrived.
        if (
            PaymentCollectionRouting::addressedPayment($input) === null
            || !$this->state->isStarted()
            || $this->state->isWatching()
            || $this->state->hasResolution()
        ) {
            return;
        }

        // The window is irrelevant now, whichever way it was going to go.
        $this->state->deadline->inspect(function (DeadlineId $deadline): void {
            $this->reaction = $this->reaction()->withCancelledDeadline($deadline);
        });

        $this->state = $this->state->deadlinePassed()->resolved($resolved->outcome, $resolved->gatewayEventId);
        $this->concludeIfResolved($input);
    }

    /**
     * End the episode the way the scheme decided — but only once the reversal that took the money
     * out has been acknowledged.
     *
     * The two facts race: a resolution can arrive while the Allocation stream still owes an
     * accounting for the reversal. Acting then would be wrong in both directions — re-allocating
     * would credit the obligation with money that had not yet left it, and closing a loss would
     * report orders whose reversal had not landed. So the resolution is remembered and this runs
     * again when the reversal completes, whichever order the two arrive in.
     *
     * A loss puts nothing back: the scheme kept the money, so the reversal is the final state
     * of the world and the episode is over as soon as it is accounted for. This is the one branch
     * that separates the two endings, and it is why the outcome has to be part of the resolution
     * rather than assumed — a resolution that always meant "won" would re-allocate funds that
     * never returned.
     *
     * On a win, the amount restored is what the stream acknowledged, never what was commanded:
     * only the acknowledged figure is money that genuinely came out.
     */
    private function concludeIfResolved(ProcessInput $input): void
    {
        if (!$this->state->isReversed() || !$this->state->hasResolution()) {
            return;
        }

        if ($this->state->wasLost()) {
            $this->announceDisputeClosed();
            $this->state = $this->state->restored();

            return;
        }

        $payment = $this->state->payment->expect('a disputed process always knows its payment');
        $order = $this->state->order->expect('a started process always knows its order');
        $disputed = $this->state->disputed->expect('a compensation records what the scheme claimed');
        $restorable = $this->state->reversedAmount(Money::zero($disputed->getCurrency()));

        if (!$restorable->isPositive()) {
            // Nothing came out — the payment had allocated nothing, or the reversal was capped to
            // zero — so there is nothing to put back and the episode is over immediately.
            $this->announceDisputeClosed();
            $this->state = $this->state->restored();

            return;
        }

        // Money came out only by a stream accounting for a reversal this saga commanded on it, and
        // `reversing()` records that stream with the movement — so the stream is known here.
        $allocation = $this->state->allocation->expect('money that came out was reversed on a commanded stream');

        // Named, because content cannot identify this one. The re-allocation puts back exactly what
        // the reversal took out, which is exactly what the original capture allocated — same stream,
        // same source, same obligation, same amount — so only what CAUSED a returning fact can tell
        // the saga's own re-allocation apart from a concurrent capture or a coincidental set of
        // spills. Derived from the event being handled, so a replay mints the same identity.
        $causation = $input->derivedIdentity('chargeback-restoration');

        $this->reaction = $this->reaction()->withCausedCommand(
            $allocation,
            new AllocateFunding(
                $allocation,
                CapturedPaymentSource::of($payment),
                $restorable,
                FundingCapacity::exactly($restorable),
            ),
            $causation,
        );
        $this->state = $this->state->restoring(
            PendingMovement::of($order, ObligationRef::forOrder($order), $restorable),
            $causation,
        );
    }

    /**
     * Fold the re-allocation's own accounting in, and close the episode once the money is
     * demonstrably back.
     *
     * Accepted only while restoring, which is what keeps an allocation fact from ever being
     * counted against a reversal — the two can carry identical amounts on the same stream from the
     * same source, and only the phase tells them apart. A spill counts too: if the obligation has
     * been funded some other way in the meantime, Allocation has nowhere to put the money and
     * saying so is how the episode still concludes rather than hanging.
     */
    private function acknowledgeRestoration(
        ProcessInput $input,
        AllocationRecorded|AllocationOverpaymentDetected $fact,
    ): void {
        $stream = $input->message->aggregateRootId();
        $held = $this->state->allocation->unwrapOr(null);
        $payment = $this->state->payment->unwrapOr(null);

        // Recognised as THIS payment's allocation activity. Deliberately not narrowed to the stream
        // this saga holds, because it holds none until a reversal goes out — and the fact that has to
        // be remembered from that period is precisely the original capture's.
        if (
            !$stream instanceof AllocationId
            || !$payment instanceof PaymentId
            || !$fact->source->equals(CapturedPaymentSource::of($payment))
        ) {
            return;
        }

        $event = $input->eventId();

        // Recognised as this payment's activity on this obligation's stream, so it is remembered NOW
        // — before the phase is even considered. The original capture's own `billing.allocation.recorded` is
        // exactly this shape and, because a restoration puts back precisely what the reversal took
        // out, carries precisely the amount the restoration expects. Only having seen it before
        // distinguishes its redelivery from the restoration's genuine acknowledgement.
        $this->state = $this->state->handled($event);

        // Gated on CAUSATION, not on content. Amount, obligation, stream and source are all reproducible
        // by a concurrent capture of this same payment, and accumulating spills is worse still — a
        // handful of unrelated overpayments summing to the offer would close the episode on money that
        // never came back. Only the identity of the command that caused a fact can settle that, so a
        // fact not carrying this saga's own causation folds NOTHING.
        //
        // Absent the header the saga therefore stalls, with its re-allocation already issued. That is
        // the intended failure: a stall is visible and recoverable, while closing a dispute on
        // unattributable money is neither. Carrying the header end to end is the framework adapter's
        // obligation — see AddressedCommand::causedBy().
        if (
            !$this->state->isRestoring()
            || !$held instanceof AllocationId
            || !$held->equals($stream)
            || !$this->state->isCausedBy(self::causationOf($input))
        ) {
            return;
        }

        $this->state = $this->state->account(static fn(PendingMovement $pending): PendingMovement => $fact
            instanceof AllocationRecorded
                ? $pending->record($event, $fact->obligation, $fact->amount)
                : $pending->spill($event, $fact->excess));

        if (!$this->state->isRestored()) {
            return;
        }

        $this->announceDisputeClosed();
        // Cleared, not completed: the payment is settled again and can be disputed afresh.
        $this->state = $this->state->restored();
    }

    /**
     * The causation the envelope carries, if any.
     *
     * A missing or malformed header is simply "no causation" rather than a fault — that is the ordinary
     * shape of every fact this saga did not cause.
     */
    private static function causationOf(ProcessInput $input): ?string
    {
        $causation = $input->message->header(MessageHeaders::CAUSATION_ID);

        return is_string($causation) && $causation !== '' ? $causation : null;
    }

    /** The episode is over and the money is where it should be. */
    private function announceDisputeClosed(): void
    {
        $this->reaction = $this->reaction()->withNotification(
            new PaymentDisputeClosed(
                $this->state->payment->expect('a disputed process always knows its payment'),
                $this->state->reversedOrders(),
                $this->state->resolution->expect('an episode only closes once the scheme has resolved it'),
                $this->state->outcome->expect('an episode only closes once the scheme has decided which way'),
            ),
        );
    }

    private function armEvidenceWindow(ProcessInput $input): void
    {
        $deadline = DeadlineId::fromString($input->derivedIdentity('chargeback-evidence'));

        $this->state = $this->state->awaitingDeadline($deadline);
        $this->reaction = $this->reaction()->withScheduledDeadline(
            $deadline,
            $input->recordedAt()->plus($this->evidenceWindow),
        );
    }

    /**
     * Tell the consumer that the money is really gone.
     *
     * Called only where the compensation has just reached `Reversed` — either because the stream
     * accounted for the exact reversal that was commanded, or because there was nothing to
     * reverse in the first place. A guard here would be unreachable, and unreachable code is
     * worse than none: it reads as a case that can happen.
     */
    private function announceReversal(): void
    {
        // Reaching Reversed is only possible through `reversing()` or `nothingToReverse()`,
        // both of which record all three of these together — so they are invariants here.
        $this->reaction = $this->reaction()->withNotification(
            new PaymentChargedBack(
                $this->state->payment->expect('a compensation always knows its payment'),
                $this->state->reversedOrders(),
                $this->state->disputed->expect('a compensation records what the scheme claimed'),
                $this->state->commanded->expect('a compensation records what it reversed'),
                $this->state->disputedAt->expect('a compensation records when the scheme recorded it'),
            ),
        );
    }
}
