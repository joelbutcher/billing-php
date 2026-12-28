<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PendingFunding;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Process\ShortfallClaim;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReleaseBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Core\Process\Notification\ShortfallSettlementUnclaimed;
use LogicException;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The saga that collects one order: it arms the payment deadline at placement, draws on the
 * customer's balance first, offers the money it collects itself (a one-shot payment and its own
 * balance draw) to the order's Allocation stream, and expires the order if the deadline passes
 * unpaid.
 *
 * One instance per order, scoped by order id. An order becomes paid because funding was allocated
 * to it, not because a gateway said yes, so this process never marks anything paid: it offers
 * money and waits for `billing.order.marked_paid`. Authorizations and mandate collections are followed by
 * {@see AuthCaptureProcess} and {@see DirectDebitCollectionProcess}, and a lender's advance is
 * shared across its orders by {@see LenderAdvanceProcess}.
 *
 * Suspending collection is yours to decide, for example while a lender considers finance for the
 * order. You call `suspendSettlement()` on the order and this process follows the
 * `billing.order.settlement_suspended` it records by standing the payment deadline down. When you call
 * `resumeSettlement()`, `billing.order.settlement_resumed` re-arms the deadline from that moment, and
 * nothing else: no prompt to the customer, because whether they need another way to pay is your
 * decision. When `billing.lender_advance.funded` names the order, the process waits for Allocation instead,
 * and a suspension still in force stays in force: a later resume re-arms the deadline there too.
 * Suspension facts are ordered by the order's stream version, which your runner must carry as
 * `__aggregate_root_version`; a repeated one, or one a later fact has overtaken, changes nothing.
 *
 * `billing.order.marked_paid` ends collection, not the process. The deadline is stood down and never
 * re-armed, no balance is drawn and no fallback is requested, but `instant` and `recurring`
 * payments that name the order are still followed and their captures offered to the order's
 * Allocation stream. A chargeback, or money going back to a lender, can take funding back after the order is
 * paid, and your paid-state handler then marks it partially paid or unpaid; the customer's next
 * card payment fills the gap, and Allocation caps it at what the order owes. A payment for an
 * order that still owes nothing arrives as `billing.allocation.overpayment_detected`. Of the customer's
 * balance, only the answer to this process's own draw is taken on once the order is paid: credit
 * you apply to the order yourself is yours to allocate.
 *
 * When the payment deadline fires, the saga commands `ExpireOrder` and collection ends at once:
 * a decline raises no fallback request and credit you apply by hand is not taken on. Payments
 * naming the order are still followed until `billing.order.expired` arrives, because the order refuses the
 * expiry if it was paid a moment earlier, and the late `billing.order.marked_paid` then moves the saga to
 * paid as usual. The order also refuses to expire while its settlement is suspended, so a
 * suspension that reaches this process after the deadline fired puts it back to collecting, held
 * until you resume.
 *
 * The process completes once the order can never need money again (`billing.order.completed`,
 * `billing.order.marked_refunded`, `billing.order.marked_partially_refunded`, `billing.order.expired`,
 * `billing.order.cancelled`, or a placement at zero) and nothing it took on is still unaccounted for. An
 * order you expire or cancel yourself closes it just as the saga's own expiry does. An expiry or
 * cancellation also closes the order's allocation with `CloseAllocation`, so money that still
 * reaches the order is recorded as an overpayment. A refund
 * never reopens collection: it produces no fall-back, and marking the order refunded completes
 * the process.
 */
final class OrderSettlementProcess implements ProcessManager
{
    private OrderSettlementState $state;

    private ?ProcessReaction $reaction = null;

    /**
     * @param Duration $paymentWindow how long the customer gets to pay — applied at placement and
     *                                again, from scratch, on every resume
     */
    public function __construct(
        private readonly Duration $paymentWindow,
        ?OrderSettlementState $state = null,
    ) {
        $this->state = $state ?? OrderSettlementState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('order_settlement');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            OrderPlaced::class => MessageHeaders::CORRELATION_ID,
            OrderMarkedPaid::class => MessageHeaders::CORRELATION_ID,
            OrderCompleted::class => MessageHeaders::CORRELATION_ID,
            OrderMarkedRefunded::class => MessageHeaders::CORRELATION_ID,
            OrderMarkedPartiallyRefunded::class => MessageHeaders::CORRELATION_ID,
            OrderExpired::class => MessageHeaders::CORRELATION_ID,
            OrderCancelled::class => MessageHeaders::CORRELATION_ID,
            BalanceAppliedToOrder::class => MessageHeaders::CORRELATION_ID,
            BalanceShortfallRecorded::class => MessageHeaders::CORRELATION_ID,
            BalanceShortfallReleased::class => MessageHeaders::CORRELATION_ID,
            BalanceShortfallWrittenOff::class => MessageHeaders::CORRELATION_ID,
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            PaymentCaptured::class => MessageHeaders::CORRELATION_ID,
            PaymentFailed::class => MessageHeaders::CORRELATION_ID,
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
            OrderSettlementSuspended::class => MessageHeaders::CORRELATION_ID,
            OrderSettlementResumed::class => MessageHeaders::CORRELATION_ID,
            LenderAdvanceFunded::class => MessageHeaders::CORRELATION_ID,
            DeadlineFired::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        // An order's own events address exactly that order's process.
        if (
            $payload instanceof OrderPlaced
            || $payload instanceof OrderMarkedPaid
            || $payload instanceof OrderCompleted
            || $payload instanceof OrderMarkedRefunded
            || $payload instanceof OrderMarkedPartiallyRefunded
            || $payload instanceof OrderExpired
            || $payload instanceof OrderCancelled
            || $payload instanceof OrderSettlementSuspended
            || $payload instanceof OrderSettlementResumed
        ) {
            $order = $message->aggregateRootId();

            return $order instanceof OrderId ? ProcessRoute::scopes($order->value) : ProcessRoute::none();
        }

        // A balance application is recorded on the balance stream but names the order it
        // funded, so it needs no fan-out and no local guessing.
        if (
            $payload instanceof BalanceAppliedToOrder
            || $payload instanceof BalanceShortfallRecorded
            || $payload instanceof BalanceShortfallReleased
            || $payload instanceof BalanceShortfallWrittenOff
        ) {
            return ProcessRoute::scopes($payload->orderId->value);
        }

        // A payment that funds an order names it; a standalone payment (a balance top-up)
        // funds none and concerns no settlement process at all.
        if ($payload instanceof PaymentInitiated) {
            return $payload->orderId->mapOrElse(
                static fn(): ProcessRoute => ProcessRoute::none(),
                static fn(OrderId $order): ProcessRoute => ProcessRoute::scopes($order->value),
            );
        }

        // An advance names the orders it pays for, so it fans out to exactly those.
        if ($payload instanceof LenderAdvanceFunded) {
            return ProcessRoute::scopes(...Vec\map(
                $payload->orderIds->toArray(),
                static fn(OrderId $order): string => $order->value,
            ));
        }

        // These name no order at all, so every instance in the workflow gets a look and
        // decides for itself whether the event concerns it.
        $broadcast =
            $payload instanceof PaymentCaptured
            || $payload instanceof PaymentFailed
            || $payload instanceof AllocationRecorded
            || $payload instanceof AllocationOverpaymentDetected
            || $payload instanceof DeadlineFired;

        return $broadcast ? ProcessRoute::everyScopeInWorkflow() : ProcessRoute::none();
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        $payload = $message->payload();
        // Placement is the one message whose order is not in state yet, so the stream it was
        // recorded on is the only identity there is.
        $order = $payload instanceof OrderPlaced ? $message->aggregateRootId() : $this->state->order->unwrapOr(null);

        if (!$order instanceof OrderId) {
            return None();
        }

        // Held money outranks everything else: it is already collected, where a draw is only
        // an offer, and the OUTSTANDING bound is what names the stream it goes to. Money IN,
        // so a per-source figure would plan against money that is already allocated.
        if ($this->state->awaiting !== []) {
            return Some(FactRequest::outstanding($order));
        }

        // An ending closes the order's allocation, and a process that has offered nothing yet
        // does not know which stream that is. Asked ahead of an owed draw: the ending drops the
        // draw, and the balance answer could not name the stream.
        if ($this->mustFindTheStreamToClose($message, $order)) {
            return Some(FactRequest::outstanding($order));
        }

        if ($payload instanceof OrderPlaced || $this->state->drawOwed) {
            return Some(FactRequest::availableBalance($order));
        }

        // Otherwise only for a message bringing this instance's own money, so a broadcast
        // capture does not put a question to the read side on behalf of every order in the
        // workflow.
        return $this->fundsThisOrder($message) ? Some(FactRequest::outstanding($order)) : None();
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        // The question the runner actually resolved facts for, read BEFORE any state moves.
        // `requires()` is state-dependent, so re-asking it mid-handle would check this
        // message's facts against a question nobody put — and a saga that mistook one bound
        // for another would move money against the wrong figure.
        $asked = $this->requires($input->message);

        $this->fold($input, $asked);

        // Whatever is still held goes out on the first message that can name a stream for
        // it, whether or not that message brought money of its own. The prerequisite a held
        // capture was waiting for — its own `billing.order.placed`, or a read model catching up —
        // arrives without announcing itself, so every message is a chance to place it. The
        // deferred half of a staged draw resumes on exactly the same terms — and so does the
        // placement's own draw, which is simply a staged draw owed from the first message.
        $this->place($input, $asked);
        $this->drawWhatIsStillOwed($input, $asked);
        $this->releaseClaim();
        $this->expireOnceTheClaimCloses($input);
    }

    /**
     * One arm per subscribed payload, and the arms are mutually exclusive — each payload is
     * exactly one of these types — so the chain is a dispatch, not a sequence of checks.
     *
     * @param Option<FactRequest> $asked
     */
    private function fold(ProcessInput $input, Option $asked): void
    {
        $payload = $input->message->payload();

        if ($payload instanceof OrderPlaced) {
            $this->start($input, $payload);
        } elseif ($payload instanceof OrderMarkedPaid) {
            if ($this->addressedOrder($input) !== null) {
                $this->settle();
            }
        } elseif ($payload instanceof OrderExpired || $payload instanceof OrderCancelled) {
            if ($this->addressedOrder($input) !== null) {
                $this->end($input, $asked);
            }
        } elseif (
            $payload instanceof OrderCompleted
            || $payload instanceof OrderMarkedRefunded
            || $payload instanceof OrderMarkedPartiallyRefunded
        ) {
            if ($this->addressedOrder($input) !== null) {
                $this->close();
            }
        } elseif ($payload instanceof BalanceAppliedToOrder) {
            $this->drawn($input, $payload);
        } elseif (
            $payload instanceof BalanceShortfallRecorded
            || $payload instanceof BalanceShortfallReleased
            || $payload instanceof BalanceShortfallWrittenOff
        ) {
            $this->followClaim($input, $payload);
        } elseif ($payload instanceof PaymentInitiated) {
            $this->follow($input, $payload);
        } elseif ($payload instanceof PaymentCaptured) {
            $this->charge($input, $payload);
        } elseif ($payload instanceof PaymentFailed) {
            $this->fail($input);
        } elseif ($payload instanceof AllocationRecorded || $payload instanceof AllocationOverpaymentDetected) {
            $this->acknowledge($input, $payload);
        } elseif ($payload instanceof DeadlineFired) {
            $this->expire($input, $payload);
        } elseif ($payload instanceof OrderSettlementSuspended) {
            $this->suspend($input);
        } elseif ($payload instanceof OrderSettlementResumed) {
            $this->resume($input);
        } elseif ($payload instanceof LenderAdvanceFunded) {
            $this->advanced($input, $payload);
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
     * The flow has run out **and** this process is holding nothing that still has to reach
     * an obligation.
     *
     * The second half is not bookkeeping. A gateway capture can pay the order in the same
     * breath as a balance debit this saga commanded is still in flight, and a capture can
     * be delivered after another source already settled the obligation. Reporting complete
     * with either outstanding invites the runner to discard exactly the state that knows
     * where the money goes — after which the late fact reaches a fresh, empty process and
     * is ignored. Held value is offered to Allocation whenever it can be, and Allocation —
     * never this saga — is what decides the surplus is an overpayment.
     *
     * A balance draw that was rejected outright answers with no fact at all: the core
     * emits nothing for a rejected draw, so nothing closes the process and it stays open.
     * Your runner must not discard it. The armed payment deadline is what eventually acts
     * on the order. A saga that has commanded money stays live until the facts
     * acknowledging it arrive, because a stall is safer than losing track of the money.
     */
    public function isComplete(): bool
    {
        return $this->state->isSettled() && !$this->state->isHoldingFunding();
    }

    public function state(): OrderSettlementState
    {
        return $this->state;
    }

    /**
     * Begin collection. The order's identity is the process's scope, and the placement
     * message must agree with it — `billing.order.placed` carries no id of its own because
     * EventSauce owns aggregate identity.
     *
     * The deadline is armed before the balance is drawn on, and stays armed either way:
     * an application is a request, and until Allocation says the obligation is settled
     * this order is still one that can go unpaid.
     *
     * **An obligation of zero is settled at placement**, with no deadline and no draw. A
     * fully offset invoice, and every corrective document that nets to credit,
     * places at zero — and nothing ever allocates to a zero obligation, so a deadline
     * armed for one could only fire, and this saga would then expire an order that owes
     * nothing. There is nothing to collect, so collection is complete as it begins.
     *
     * The balance-first draw is not put here. It is *owed* from this moment, and
     * {@see self::drawWhatIsStillOwed()} — which runs on this very message — puts it when the
     * facts answer the balance question, exactly as it would put a draw staged behind early
     * money. Nothing can have been offered to an obligation before the order was known, so
     * the remainder it draws against is the whole amount due; and a placement whose facts
     * carried a different bound, or no answer at all, leaves the draw owed for the next
     * message. Two code paths for one draw could only drift apart.
     */
    private function start(ProcessInput $input, OrderPlaced $placed): void
    {
        $order = $this->addressedOrder($input);

        if ($this->state->isStarted() || $order === null) {
            return;
        }

        // A suspension can reach this process before the placement does, since dispatch is
        // unordered. The order is then held, and no deadline is armed until you resume it.
        $deadline = $this->state->suspended
            ? null
            : DeadlineId::fromString($input->derivedIdentity('payment-deadline'));
        $this->state = $this->state->started($order, $placed->totals->amountDue, $deadline);

        if ($placed->totals->amountDue->isZero()) {
            $this->state = $this->state->completed();

            return;
        }

        if ($deadline !== null) {
            $this->armDeadline($order, $deadline, $placed->placedAt);
        }

        $this->state = $this->state->owingDraw();
    }

    /**
     * @param Option<FactRequest> $asked
     */
    private function drawOnBalance(ProcessInput $input, OrderId $order, Money $ceiling, Option $asked): bool
    {
        $available = $this->availableBalance($input, $asked);

        // UNANSWERED, and reported as such — never as "no credit". The facts resolved a
        // different question, could not answer for this order, or came back in a currency
        // that cannot be compared with the obligation; none of those is evidence the customer
        // has nothing to spend. Fail-closed is the same rule the fact channel applies
        // everywhere else, and here it means the draw is put again rather than skipped.
        if (
            $available === null
            || $available->available->getCurrency()->getCurrencyCode() !== $ceiling->getCurrency()->getCurrencyCode()
        ) {
            return false;
        }

        // A balance that settles shortfalls from credit is drawn on through its claim instead.
        if ($available->settlesShortfalls) {
            $this->claimShortfall($available, $order, $ceiling);

            return true;
        }

        $offer = Money::min($available->available, $ceiling);

        // Answered, and the answer was that there is nothing to spend. Nothing is commanded —
        // the balance rejects a non-positive application, and a command that moves no money
        // is noise in the audit trail.
        if ($offer->isPositive()) {
            $this->reaction = $this->reaction()->withCommand(
                $available->balance,
                new ApplyBalanceToOrder($available->balance, $order, $offer),
            );
            $this->state = $this->state->offering($available->balance, $offer);
        }

        return true;
    }

    /**
     * The draw on a balance that settles shortfalls from credit, as ONE instruction: claim
     * the whole remainder, and the balance draws what it holds against the claim in the same
     * write, recorded as the claim's first settlement, and leaves the rest for later credit.
     *
     * One write is what makes it safe. Put as a claim and a separate draw, a credit landing
     * between the two would pay the whole claim and the draw would then take the same share
     * again; and a draw refused on a stale read would leave its share claimed by nobody. Here
     * the balance decides from what it holds at that moment, and every penny of the remainder
     * is on one of its facts. Put once: only the draw owed from placement reaches here.
     */
    private function claimShortfall(AvailableBalance $available, OrderId $order, Money $remainder): void
    {
        $this->reaction = $this->reaction()->withCommand(
            $available->balance,
            new RecordBalanceShortfall($available->balance, $order, $remainder),
        );
        $this->state = $this->state->claimingShortfall($available->balance, $remainder);
    }

    /**
     * Fold the balance's own record of this process's claim: recorded, or closed by a release
     * or a write-off. A write-off closes the claim exactly as a release does: the balance will
     * answer no later release, so the process must not wait for one.
     * Matched on the balance the claim was asked of and the order it names.
     */
    private function followClaim(
        ProcessInput $input,
        BalanceShortfallRecorded|BalanceShortfallReleased|BalanceShortfallWrittenOff $fact,
    ): void {
        if (!$this->isOwnClaim($fact->orderId, $input->message->aggregateRootId())) {
            return;
        }

        // A release closes the claim only once this process has seen every settlement it
        // counted: dispatch is unordered, so one recorded before the release can arrive after it,
        // and only this process allocates it.
        $this->state = $this->state->claim(static fn(ShortfallClaim $claim): ShortfallClaim => $fact
            instanceof BalanceShortfallRecorded
                ? $claim->recorded()
                : $claim->release($fact->settled));
    }

    /** True when a fact on `$stream` naming `$order` belongs to the claim this process asked for. */
    private function isOwnClaim(OrderId $order, ?AggregateRootId $stream): bool
    {
        return (
            $stream instanceof CustomerBalanceId
            && $this->state->shortfall->isSomeAnd(
                static fn(ShortfallClaim $claim): bool => $claim->balance->equals($stream),
            )
            && $this->state->order->isSomeAnd(static fn(OrderId $own): bool => $own->equals($order))
        );
    }

    /**
     * New credit paid part or all of this process's claim. Taken on at first sight, and
     * whatever else has happened, for the same reason the answer to a draw is: the credit has
     * left the balance, and only Allocation may decide that it is more than the order needs.
     */
    private function settlementArrived(ProcessInput $input, BalanceAppliedToOrder $applied): void
    {
        $balance = $this->state->shortfall->map(static fn(ShortfallClaim $claim): CustomerBalanceId => $claim->balance);
        $stream = $input->message->aggregateRootId();

        if ($this->state->hasApplied($input->eventId())) {
            return;
        }

        if (!$this->isOwnClaim($applied->orderId, $stream)) {
            $this->unclaimedSettlement($input, $applied, $stream);

            return;
        }

        $this->state = $this->state
            ->shortfallSettled($input->eventId(), $applied->amount)
            ->awaitingPlacement(
                new PendingFunding(
                    FundingSourceRef::balanceApplication($balance->expect('an own claim names its balance')->value),
                    $applied->amount,
                ),
            );
    }

    /**
     * A settlement for this process's order that no claim of its own accounts for. The money
     * has already left the balance and nothing here will allocate it, so it is raised rather
     * than dropped: once per fact, remembered with the other applications. Almost always the
     * settlement carried the credit's correlation, not the order's, and reached a fresh
     * process. A settlement for another order, or from a stream that is not a balance, is not
     * this process's to raise.
     */
    private function unclaimedSettlement(
        ProcessInput $input,
        BalanceAppliedToOrder $applied,
        ?AggregateRootId $stream,
    ): void {
        $scope = $input->scope()->unwrapOr(null);

        if (
            !$stream instanceof CustomerBalanceId
            || $scope === null
            || !$applied->orderId->equals(OrderId::fromString($scope))
        ) {
            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new ShortfallSettlementUnclaimed($applied->orderId, $stream, $applied->amount, $input->recordedAt()),
        );
        $this->state = $this->state->noted($input->eventId());
    }

    /**
     * Once the order is paid, or other money has reached it while it is collected, ask the
     * balance to give up what is left of this process's claim, so no later credit pays more
     * than the order needs. Asked only once the claim is known to be recorded, so the release
     * always reaches the balance after the claim it releases, and asked once.
     *
     * Never once the order is expiring or final. The claim is the instruction to settle a
     * receivable the ledger still holds, so it stays open until the order is paid or you write
     * it off.
     */
    private function releaseClaim(): void
    {
        $claim = $this->state->shortfall->unwrapOr(null);
        $reason = $this->releaseReason();

        if (!$claim instanceof ShortfallClaim || !$claim->awaitsRelease() || $reason === null) {
            return;
        }

        $order = $this->state->order->expect('a process that claimed has been placed');

        $this->reaction = $this->reaction()->withCommand(
            $claim->balance,
            new ReleaseBalanceShortfall($claim->balance, $order, $reason),
        );
        $this->state = $this->state->claim(static fn(ShortfallClaim $held): ShortfallClaim => $held->releasing());
    }

    /**
     * Why this process would release its claim now, or null while it should hold it.
     *
     * Only a paid order, or other money reaching the order while it is still collected,
     * releases a claim that still has something outstanding. A final order does not: the
     * receivable the claim settles is still owed, so the claim stays open until you write it off
     * (or release it yourself, with the reason you have), and this process stays open with it.
     * A claim with nothing outstanding needs no release at all.
     */
    private function releaseReason(): ?ShortfallReleaseReason
    {
        // An expiring process never holds a claim that still awaits a release: it expires only
        // once its claim is closed or settled in full.
        return match (true) {
            $this->state->phase === SettlementPhase::Paid => ShortfallReleaseReason::PaidElsewhere,
            $this->state->phase === SettlementPhase::Complete => null,
            $this->state->shortfall->isSomeAnd(static fn(ShortfallClaim $claim): bool => $claim->superseded)
                => ShortfallReleaseReason::Superseded,
            default => null,
        };
    }

    private function drawn(ProcessInput $input, BalanceAppliedToOrder $applied): void
    {
        if ($applied->settlesShortfall) {
            $this->settlementArrived($input, $applied);

            return;
        }

        // A process that claims puts no separate draw, so any other application to this order,
        // from the claimed balance or another one, is credit applied by hand. No balance takes
        // such an application off the claim (it may even have landed before the claim did), so
        // the claim no longer measures what the order needs, and it is released. The application
        // itself is yours to allocate: this process never offered, so it does not take it on.
        //
        // Credit applied by hand while the draw is still owed has the same effect before the
        // claim exists: drawing the whole remainder then would ask for money the order already
        // has, and the balance would pay what it holds against it at once. So the draw is
        // dropped, and what the order still owes is collected like any other order's.
        if (
            $input->message->aggregateRootId() instanceof CustomerBalanceId
            && $this->state->order->isSomeAnd(static fn(OrderId $own): bool => $own->equals($applied->orderId))
        ) {
            $this->supersedeClaim();
            $this->state = $this->state->drawMade();
        }

        $this->takeOn($input, $applied);
    }

    private function takeOn(ProcessInput $input, BalanceAppliedToOrder $applied): void
    {
        $order = $this->state->order->unwrapOr(null);
        $drawnOn = $this->state->balance->unwrapOr(null);
        $stream = $input->message->aggregateRootId();

        if (
            !$order instanceof OrderId
            || !$drawnOn instanceof CustomerBalanceId
            || !$stream instanceof CustomerBalanceId
            || !$drawnOn->equals($stream)
            || !$applied->orderId->equals($order)
            // Dispatch is at-least-once. Two genuine applications can carry equal amounts,
            // so the envelope's own identity is the only thing that tells a redelivery from
            // a second draw.
            || $this->state->hasApplied($input->eventId())
            // Once collection is over (the order expiring, paid, or final), only the answer to this
            // process's own draw is taken on. The balance aggregate applies exactly what it is
            // asked for, so that answer is an application for exactly the outstanding offer.
            // Anything else on the stream is credit you applied yourself, and allocating it here
            // as well as by hand would fund the order twice from one source.
            || $this->state->isCollectionOver() && !$this->answersOutstandingDraw($applied->amount)
        ) {
            return;
        }

        // Taken on at FIRST sight, and taken on whatever else has happened — including the
        // order having been paid by a gateway while this debit was in flight. The credit has
        // left the customer's balance; refusing it here would leave that money on no
        // obligation at all, where offering it lets Allocation cap and spill it as the
        // overpayment it actually is.
        $this->reportShortfall($input, $order, $applied->amount);
        $this->state = $this->state
            ->applied($input->eventId())
            ->awaitingPlacement(
                new PendingFunding(
                    // Keyed on the BALANCE STREAM, for the same reason a captured payment is keyed
                    // on its payment and an advance on its own stream: `billing.balance.applied_to_order` and
                    // the `billing.balance.application_reversed` that later undoes it share no reference of
                    // their own, and Allocation bounds a reversal by that source's own net. A source
                    // keyed on either event could not be named by the other.
                    FundingSourceRef::balanceApplication($drawnOn->value),
                    $applied->amount,
                ),
            );
    }

    /** True when this amount is exactly what this process asked the balance for and has not yet seen. */
    private function answersOutstandingDraw(Money $applied): bool
    {
        return $this->state->offered->isSomeAnd(static fn(Money $offered): bool => $offered->isEqualTo($applied));
    }

    /**
     * The balance covered less than it was offered, so that much still has to be collected
     * some other way. From the customer's side that is the same event as a declined payment,
     * so it fires the same hook.
     *
     * A wholly rejected draw produces no fact and so reaches none of this — deliberately:
     * nothing was allocated, the obligation is untouched in Allocation's own accounting,
     * and the armed payment deadline is what eventually acts on an order nobody paid.
     */
    private function reportShortfall(ProcessInput $input, OrderId $order, Money $applied): void
    {
        $offered = $this->state->offered->unwrapOr(null);

        if (!$offered instanceof Money || !$applied->isLessThan($offered)) {
            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new FallbackPaymentMethodRequested($order, $offered->minus($applied), $input->recordedAt()),
        );
    }

    /**
     * Remember a one-shot payment opened against this order, so its capture can be
     * recognised later — captures are recorded on the payment stream and name no order.
     *
     * Only the families nobody else follows: an authorization belongs to
     * {@see AuthCaptureProcess}, a mandate collection to
     * {@see DirectDebitCollectionProcess}. Taking those here would allocate the same capture twice.
     */
    private function follow(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = $input->message->aggregateRootId();
        $funded = $initiated->orderId->unwrapOr(null);
        // Checked against the SCOPE, not against state. `billing.payment.initiated` is on another
        // stream and dispatch is unordered, so it can easily arrive before this process's
        // own `billing.order.placed`; requiring the placement first would discard the funder
        // permanently, and the capture that follows it would then be ignored as belonging
        // to nobody. The scope IS the order this instance is for, so it answers "is this
        // payment mine?" just as well and is available from the first message.
        $scope = $input->scope()->unwrapOr(null);
        $oneShot = $initiated->family === MethodFamily::Instant || $initiated->family === MethodFamily::Recurring;

        if (
            // A payment opened after the order became final is new work, not money in flight.
            $this->state->isSettled()
            || !$oneShot
            || !$payment instanceof PaymentId
            || $scope === null
            || !$funded instanceof OrderId
            || !$funded->equals(OrderId::fromString($scope))
            // A redelivered initiation must not add the payment twice, or a single capture
            // would look like two funders of one order.
            || $this->state->isFundedBy($payment)
        ) {
            return;
        }

        $this->state = $this->state->fundedBy($payment);
    }

    private function charge(ProcessInput $input, PaymentCaptured $captured): void
    {
        $payment = $input->message->aggregateRootId();

        if (
            !$payment instanceof PaymentId
            || !$this->state->isFundedBy($payment)
            // A gateway can resend a capture webhook. The key is the gateway's event id
            // PAIRED WITH ITS PAYMENT: this process is scoped to an order and may follow
            // several payment streams, and a gateway id is unique only within the one it was
            // issued for.
            || $this->state->hasCollected($payment, $captured->gatewayEventId)
        ) {
            return;
        }

        // Owned at first sight, then placed if it can be. It may not be placeable yet — the
        // capture can outrun its own `billing.order.placed`, or the read side may not yet be able to
        // name the stream — and the money is real either way, so it is held rather than
        // dropped in the hope of a redelivery that at-least-once never promised.
        // A one-shot payment captures once and once only — its lifecycle allows nothing after
        // `Captured` but a dispute, which belongs to {@see ChargebackProcess} — so this both
        // takes the money on and closes the funder out.
        $this->supersedeClaim();
        $this->state = $this->state
            ->collected($payment, $captured->gatewayEventId)
            ->awaitingPlacement(new PendingFunding(CapturedPaymentSource::of($payment), $captured->amount))
            ->funderTerminated($payment);
    }

    /**
     * Other money has reached the order, so a claim sized before it arrived would have later
     * credit pay more than the order still needs, and Allocation would spill the excess as an
     * overpayment of the customer's own credit. The claim is released instead (see
     * {@see self::releaseClaim()}), and whatever the order still owes is collected like any
     * other order's.
     */
    private function supersedeClaim(): void
    {
        $this->state = $this->state->claim(static fn(ShortfallClaim $claim): ShortfallClaim => $claim->supersede());
    }

    /**
     * Offer everything this process is holding to the obligation, oldest first, and let go
     * of it.
     *
     * No rolling bound, unlike a compensation: over-*offering* an obligation is safe by
     * design — Allocation is the authoritative cap, applies what fits and spills the rest as
     * an overpayment fact — whereas over-*reversing* one takes money that was never there.
     * So the whole of what is held is offered, and the surplus is a fact rather than a
     * silent truncation.
     *
     * @param Option<FactRequest> $asked
     */
    private function place(ProcessInput $input, Option $asked): void
    {
        $target = $this->state->awaiting === [] ? null : $this->obligation($input, $asked);

        if ($target === null) {
            return;
        }

        /** @var list<PendingFunding> $offered */
        $offered = [];

        foreach ($this->state->awaiting as $funding) {
            // Allocation rejects a non-positive offer, and a command that moves no money is
            // noise in the audit trail — nor is there anything for a stream to answer for.
            if (!$funding->amount->isPositive()) {
                continue;
            }

            $this->reaction = $this->reaction()->withCommand(
                $target->allocation,
                new AllocateFunding(
                    $target->allocation,
                    $funding->source,
                    $funding->amount,
                    FundingCapacity::exactly($funding->amount),
                ),
            );
            $offered[] = $funding;
        }

        // Held no longer, but not finished with: each offer becomes a movement this process
        // waits on. `billing.order.marked_paid` cannot stand in for that answer — it proves the ORDER
        // settled, which another source may have done, and an offer that is wholly spilled
        // produces no paid event at all.
        $this->state = $this->state->offeredTo($target->allocation, ObligationRef::forOrder($target->order), $offered);
    }

    /**
     * Fold what the Allocation stream did with one of this process's offers into that
     * offer's movement.
     *
     * Matched on the stream the fact was recorded on and the funding source it names, so
     * another source's activity on the same obligation — a lender advance, an
     * authorization's capture, another order's payment — can never be mistaken for ours.
     * That pairing is the only reliable one available, because
     * `billing.allocation.overpayment_detected` carries no obligation at all.
     *
     * Every fact is folded in at most once, by {@see EventId}, and a movement settles only on
     * **exact** equality with what was offered — never `>=` — so a redelivery can neither
     * double-count nor let the process finish on money that has not landed.
     */
    private function acknowledge(ProcessInput $input, AllocationRecorded|AllocationOverpaymentDetected $fact): void
    {
        $stream = $input->message->aggregateRootId();
        $held = $this->state->allocation->unwrapOr(null);

        if (!$stream instanceof AllocationId || !$held instanceof AllocationId || !$held->equals($stream)) {
            return;
        }

        $event = $input->eventId();

        if ($fact instanceof AllocationRecorded) {
            $this->state = $this->state->account(
                $fact->source,
                static fn(PendingMovement $movement): PendingMovement => $movement->record(
                    $event,
                    $fact->obligation,
                    $fact->amount,
                ),
            );

            return;
        }

        // The stream processed this source's offer; it simply had no room for all of it.
        // Ignoring the spill would leave the process waiting for ever on an obligation that
        // was already full, and would hide that this much of the money never landed on an
        // order.
        $this->state = $this->state->account(
            $fact->source,
            static fn(PendingMovement $movement): PendingMovement => $movement->spill($event, $fact->excess),
        );
    }

    /**
     * Put the half of a staged draw that is still owed, capped to what the order actually has
     * left to fund.
     *
     * The remainder is derived from what the Allocation stream has **recorded**, not from
     * what was offered it: an offer can be capped or spilled, and a draw planned on the offer
     * would leave the order short by exactly the difference.
     *
     * @param Option<FactRequest> $asked
     */
    private function drawWhatIsStillOwed(ProcessInput $input, Option $asked): void
    {
        // Attempted only on a message whose facts answer the balance question. On any other
        // the debt simply stands: `requires()` asks for the balance bound on the next message
        // precisely because it is still owed.
        //
        // A settled or expiring obligation carries no debt at all — {@see
        // OrderSettlementState::completed()} and {@see OrderSettlementState::expiring()} drop
        // it — so this never draws against an order some other source has already paid, or one
        // nobody is going to pay.
        if (
            !$this->state->drawOwed
            || !self::askedForBalance($asked)
            // And only once every penny this process owns has been explained by the stream. The
            // remainder is derived from what the stream RECORDED, so drawing while money is still
            // in flight would compute it as though that money had not arrived — and offer the
            // customer's credit for a share of the order a capture has already paid. Money HELD
            // but not yet offered counts here too: `requires()` gives held money top priority, so
            // the next message places it and the draw resolves against real recorded amounts.
            || $this->state->hasFundingInFlight()
        ) {
            return;
        }

        // Only {@see self::start()} owes a draw, and it does so having just recorded both.
        $order = $this->state->order->expect('a process that owes a draw has been placed');
        $due = $this->state->amountDue->expect('a placed order has a frozen total');
        $remainder = $due->minus($this->state->funded(Money::zero($due->getCurrency())));

        // Nothing left to fund, so nothing left to owe: money already collected covered the
        // order, and drawing on the customer's credit as well would only spill straight back.
        // Otherwise settled only by a real answer — including a valid explicit zero, because
        // a customer who genuinely holds no credit is done. An unanswered question leaves the
        // debt standing, and `requires()` puts it to the read side again on the next message.
        if (!$remainder->isPositive() || $this->drawOnBalance($input, $order, $remainder, $asked)) {
            $this->state = $this->state->drawMade();
        }
    }

    /**
     * True when the facts resolved for this message answer the balance-first question.
     *
     * @param Option<FactRequest> $asked
     */
    private static function askedForBalance(Option $asked): bool
    {
        return $asked->isSomeAnd(
            static fn(FactRequest $request): bool => $request->kind === FactKind::AvailableBalance,
        );
    }

    /**
     * A one-shot funder was declined. Nothing was collected and nothing was allocated, so
     * there is nothing to place, but this payment can bring no more, which is what lets the
     * process stop waiting on it. It is also a collection dead end: the customer needs
     * another way to pay, so the same hook a failed direct debit fires is raised here.
     *
     * Not once collection is over: the order has been told to expire, has been paid, or is final.
     * An expiring or final order needs no other way to pay, and for a paid one the hook would
     * carry the order's frozen total, which is not what a part-funded order owes. You still
     * receive `billing.payment.failed` for the decline itself.
     */
    private function fail(ProcessInput $input): void
    {
        $payment = $input->message->aggregateRootId();

        if (
            !$payment instanceof PaymentId
            || !$this->state->isFundedBy($payment)
            // Redelivery: the dead end has already been reported and asking the
            // customer twice for one decline is a second dunning cycle, not a retry.
            || $this->state->hasTerminated($payment)
        ) {
            return;
        }

        $this->state = $this->state->funderTerminated($payment);

        if ($this->state->isCollectionOver()) {
            return;
        }

        // Silent before placement, by construction: the order's frozen total is what
        // the hook carries, and there is no total to carry until the order is placed.
        $this->state->amountDue->inspect(function (Money $due) use ($input): void {
            $order = $this->state->order->expect('an order with a frozen total is a placed order');

            $this->reaction = $this->reaction()->withNotification(
                new FallbackPaymentMethodRequested($order, $due, $input->recordedAt()),
            );
        });
    }

    /**
     * The order has been paid: collection is over, and the deadline is stood down. The process
     * stays open and goes on following one-shot payments, because the order can still fall
     * back. Marking a paid order paid again (after a re-payment, or on redelivery) changes
     * nothing; a final order is never reopened.
     */
    private function settle(): void
    {
        if ($this->state->isSettled() || !$this->state->isStarted()) {
            return;
        }

        $this->standDownDeadline();
        $this->state = $this->state->paid();
    }

    /**
     * The order is final and can never need money again: completed, refunded, expired or
     * cancelled ({@see self::end()} closes the allocation of the last two first). Any deadline still held is stood down, which matters when this event is handled
     * before `billing.order.marked_paid`, or when you cancel an order still being collected. An expiry
     * this process commanded itself arrives here too, and is what closes the process.
     */
    private function close(): void
    {
        if (!$this->state->isStarted()) {
            return;
        }

        $this->standDownDeadline();
        $this->state = $this->state->completed();
    }

    /**
     * The order was cancelled or expired, so it can never be paid. Its allocation is closed, so
     * money that still reaches it (a late collection, a settlement already in flight, money this
     * process still holds) is recorded as an overpayment rather than paying an order that no
     * longer exists. Then the process closes as for any final order.
     *
     * The stream is the one this process has offered to, or the one the read side names for the
     * order; your `ObligationTargetResolver` must keep answering for an ended order. The process
     * does not wait for `billing.allocation.closed`: closing moves no money and is never refused.
     * A completed or refunded order's allocation stays open, because a reversed refund restores
     * funding into it.
     *
     * A repeated ending on a process already final commands nothing.
     *
     * @param Option<FactRequest> $asked
     */
    private function end(ProcessInput $input, Option $asked): void
    {
        if (!$this->state->isStarted() || $this->state->isSettled()) {
            return;
        }

        $stream = $this->state->allocation->unwrapOr(null) ?? $this->obligation($input, $asked)?->allocation;

        if ($stream instanceof AllocationId) {
            $this->reaction = $this->reaction()->withCommand($stream, new CloseAllocation($stream));
        }

        $this->close();
    }

    /**
     * True for this order's own cancellation or expiry while this process is still live and has
     * not yet learned which allocation stream is the order's.
     */
    private function mustFindTheStreamToClose(Message $message, OrderId $order): bool
    {
        $payload = $message->payload();
        $stream = $message->aggregateRootId();

        return (
            ($payload instanceof OrderExpired || $payload instanceof OrderCancelled)
            && $stream instanceof OrderId
            && $stream->equals($order)
            && !$this->state->isSettled()
            && $this->state->allocation->isNone()
        );
    }

    /**
     * A payment deadline came due. Accepted only if it is the deadline this process
     * currently holds: a firing for a cancelled or superseded deadline, or a duplicate
     * delivery of one already acted on, must expire nothing.
     *
     * Commanding the expiry does not end the process. The order refuses it if it was paid
     * just before the deadline fired, with `billing.order.marked_paid` still on its way here, and a
     * process that had already closed would then ignore the payment that fills the gap after a
     * later fall-back. So collection ends now (the deadline and any owed draw are dropped, and
     * nothing further is asked of the customer), payments naming the order are
     * still followed, and `billing.order.expired` closes the process when the order actually expires.
     */
    private function expire(ProcessInput $input, DeadlineFired $fired): void
    {
        $order = $this->state->order->unwrapOr(null);
        $held = $this->state->deadline->unwrapOr(null);

        if (!$order instanceof OrderId || !$held instanceof DeadlineId || !$held->equals($fired->deadline)) {
            return;
        }

        // An order whose remainder is claimed on a balance stays open while the claim does. The
        // claim is the instruction to settle a receivable the ledger still holds, so expiring the
        // order would leave later credit paying a claim nothing can allocate.
        if ($this->claimHoldsTheOrderOpen()) {
            $this->state = $this->state->expiryHeldByClaim();

            return;
        }

        $this->reaction = $this->reaction()->withCommand($order, new ExpireOrder($fired->firedAt));
        $this->state = $this->state->expiring();
    }

    /** True while the claim is still an open instruction: neither closed nor settled in full. */
    private function claimHoldsTheOrderOpen(): bool
    {
        return $this->state->shortfall->isSomeAnd(
            static fn(ShortfallClaim $claim): bool => !$claim->released && $claim->isOpen(),
        );
    }

    /**
     * The deadline passed while a claim held the order open, and the claim has now been closed
     * by a write-off or a release: the order no longer waits on it, so it is asked to expire.
     * That holds while an advance it landed is still being allocated, as an armed deadline would:
     * until `billing.order.marked_paid` proves the advance settled the order, expiry is still the outcome.
     * A claim credit settles in full needs nothing: the order is being paid. A suspended order
     * would refuse the expiry, so it is not asked; resuming it arms a fresh deadline instead.
     */
    private function expireOnceTheClaimCloses(ProcessInput $input): void
    {
        $order = $this->state->order->unwrapOr(null);

        if (
            !$order instanceof OrderId
            || !$this->state->expiryHeld
            || $this->state->suspended
            || $this->state->phase !== SettlementPhase::Collecting
            && $this->state->phase !== SettlementPhase::AwaitingAllocation
            || !$this->state->shortfall->isSomeAnd(static fn(ShortfallClaim $claim): bool => $claim->released)
        ) {
            return;
        }

        $this->reaction = $this->reaction()->withCommand($order, new ExpireOrder($input->recordedAt()));
        $this->state = $this->state->expiring();
    }

    /**
     * You suspended the order's settlement: the payment deadline, if one is held, is stood down
     * until you resume it, whether the process is still collecting or already waiting on an
     * advance's allocation.
     *
     * Suspension facts are applied newest first, by the order's stream version: a repeated or
     * older suspension, one that arrives after a later resume, changes nothing. It is recorded
     * even before the placement arrives, so placement arms no deadline for a held order.
     */
    private function suspend(ProcessInput $input): void
    {
        $version = $this->newerSuspensionFact($input);

        if ($version === null) {
            return;
        }

        $this->standDownDeadline();
        $this->state = $this->state->suspendedAt($version);
    }

    /**
     * You resumed the order's settlement: a fresh payment deadline is armed from the moment the
     * order recorded the resume, as the envelope's recording time carries it, so a redelivery
     * reproduces the same deadline. Nothing is asked of the customer: you resumed, so whether they
     * need another way to pay is yours to say.
     *
     * Every resume applied gives a fresh deadline from its own instant, standing down any deadline
     * still held: a resume that overtook its suspension must not leave the order on the
     * placement's older deadline, which could end the window you gave from the resume. A process
     * that was told to expire the order goes back to collecting first: either the order refused
     * that expiry because it was suspended, or it expires and `billing.order.expired` closes this process.
     * Once the order is paid or final, nothing is re-armed.
     */
    private function resume(ProcessInput $input): void
    {
        $version = $this->newerSuspensionFact($input);

        if ($version === null) {
            return;
        }

        $this->state = $this->state->resumedAt($version);
        $order = $this->state->order->unwrapOr(null);

        if (!$order instanceof OrderId || !SettlementSuspension::rearms($this->state->phase)) {
            return;
        }

        $this->standDownDeadline();
        $deadline = DeadlineId::fromString($input->derivedIdentity('payment-deadline'));

        $this->state = $this->state->rearmed($deadline);
        $this->armDeadline($order, $deadline, $input->recordedAt());
    }

    /**
     * The order-stream version of a suspension fact for this order that is newer than any
     * applied, or `null` when it is another order's, repeated or overtaken.
     *
     * @return int<1, max>|null
     */
    private function newerSuspensionFact(ProcessInput $input): ?int
    {
        if ($this->addressedOrder($input) === null) {
            return null;
        }

        $version = $input->streamVersion();

        return $this->state->isNewerSuspensionFact($version) ? $version : null;
    }

    /**
     * A lender's advance names this order: the advance is on its way to Allocation. Nothing to
     * command and nothing to stand down: an armed deadline stays armed until `billing.order.marked_paid`
     * proves the advance actually settled this order.
     *
     * The advance is what supersedes a claim on the balance. Credit that settled the claim while
     * finance was pending has already left the balance, so Allocation spills whatever the advance
     * then over-funds as an overpayment for you to give back.
     */
    private function advanced(ProcessInput $input, LenderAdvanceFunded $funded): void
    {
        $order = $this->state->order->unwrapOr(null);

        if (
            !$order instanceof OrderId
            || !Iter\any($funded->orderIds, static fn(OrderId $named): bool => $named->equals($order))
            || !SettlementSuspension::awaitsAllocation($this->state->phase)
        ) {
            return;
        }

        $this->supersedeClaim();
        $this->state = $this->state->awaitingAllocation();
    }

    /**
     * Command the order to record the deadline, and instruct the runner to arm it with an
     * action that will actually expire the order when it fires. The instant is derived
     * from the event being handled, never from a clock.
     */
    private function armDeadline(OrderId $order, DeadlineId $deadline, Instant $from): void
    {
        $at = SettlementSuspension::resumeDeadlineAt($from, $this->paymentWindow);

        $this->reaction = $this
            ->reaction()
            ->withCommand($order, new SetPaymentDeadline($deadline, $at))
            ->withScheduledDeadline($deadline, $at);
    }

    private function standDownDeadline(): void
    {
        $this->state->deadline->inspect(function (DeadlineId $deadline): void {
            $this->reaction = $this->reaction()->withCancelledDeadline($deadline);
        });
    }

    /**
     * True when this funding message is one this instance may act on — the same identity
     * checks the handlers make, hoisted so {@see self::requires()} asks the read side only
     * on behalf of the process the money is actually for.
     */
    private function fundsThisOrder(Message $message): bool
    {
        $payload = $message->payload();
        $stream = $message->aggregateRootId();
        $order = $this->state->order->unwrapOr(null);

        if ($payload instanceof BalanceAppliedToOrder && $payload->settlesShortfall) {
            return $this->isOwnClaim($payload->orderId, $stream);
        }

        if ($payload instanceof BalanceAppliedToOrder) {
            $drawnOn = $this->state->balance->unwrapOr(null);

            return (
                $order instanceof OrderId
                && $drawnOn instanceof CustomerBalanceId
                && $stream instanceof CustomerBalanceId
                && $drawnOn->equals($stream)
                && $payload->orderId->equals($order)
            );
        }

        return $payload instanceof PaymentCaptured && $stream instanceof PaymentId && $this->state->isFundedBy($stream);
    }

    /**
     * The single obligation this order's funding goes to, but only when the runner answered
     * the exact question that was asked. `None` on any mismatch, and that is the safe
     * answer: a wrong-bound or missing answer would allocate against the wrong figure.
     *
     * @param Option<FactRequest> $asked
     */
    private function obligation(ProcessInput $input, Option $asked): ?ObligationTarget
    {
        return PaymentCollectionAccounting::target($input, $asked)->unwrapOr(null);
    }

    /**
     * The credit this order may draw on, or `null` when the facts do not answer the
     * question that was asked. One order was asked about, so exactly one answer is an
     * answer — anything else is a resolver that answered something else.
     *
     * @param Option<FactRequest> $asked
     */
    private function availableBalance(ProcessInput $input, Option $asked): ?AvailableBalance
    {
        $answered = $asked
            ->andThen(static fn(FactRequest $request): Option => $input->facts->balances($request))
            ->unwrapOr(null);

        return $answered === null || Iter\count($answered) !== 1 ? null : $answered[0];
    }

    /**
     * The order this event is for, when it really is this process's order — the scope from
     * the state key and the stream the event was recorded on must agree. `null` means the
     * message is not ours: broadcast fan-out and redelivery both make that a real case, and
     * acting on it would command someone else's order.
     */
    private function addressedOrder(ProcessInput $input): ?OrderId
    {
        $scope = $input->scope()->unwrapOr(null);
        $addressed = $input->message->aggregateRootId();

        if ($scope === null || !$addressed instanceof OrderId || !$addressed->equals(OrderId::fromString($scope))) {
            return null;
        }

        return $addressed;
    }
}
