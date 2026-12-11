<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Financing\Event\AdvanceReturn;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Financing\Event\SplitsReturn;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use LogicException;
use Psl\Type;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The saga that takes money going back to a lender out of the orders its advance paid for. On a
 * recorded clawback, refund to the lender or early ending it reverses that much of what the
 * advance allocated, across the orders in the advance's priority, and raises
 * {@see LenderAdvanceReturned} once every reversal of that return has been acknowledged, or
 * {@see LenderAdvanceEndingReturned} for an early ending, which reports both of its parts.
 *
 * One instance per advance, scoped by the advance's id, so that two returns never plan against
 * the same money. The read side may not yet show a reversal already commanded, so each stream is
 * bounded by the read side's figure or by what this saga knows the advance has left there,
 * whichever is lower: a reversal is never refused for asking more than a stream holds, and no
 * return waits for ever. Each return carries the advance's orders, so the saga needs nothing
 * remembered from the advance itself.
 *
 * It never completes, like {@see RefundProcess}: a lender can take more back for as long as any of
 * the advance is left, and the record of returns already planned is what makes redelivery safe.
 *
 * A reversal is bounded by what this advance allocated, never by an obligation's total, so a
 * return can never reverse a deposit the customer paid themselves. When the lender takes back
 * more than the advance still has allocated, the notification carries the difference as a
 * shortfall rather than hiding it.
 *
 * **Its reversals demand causation.** Two returns on one advance can reverse the same amount on
 * the same stream, and one `billing.allocation.reversed` would then acknowledge both. Each command names
 * the causation its facts must carry back, and your runner must copy it onto them as the
 * `causation_id` header; a reversal without it acknowledges nothing, and the saga waits.
 */
final class LenderAdvanceReturnProcess implements ProcessManager
{
    private LenderAdvanceReturnState $state;

    private ?ProcessReaction $reaction = null;

    public function __construct(?LenderAdvanceReturnState $state = null)
    {
        $this->state = $state ?? LenderAdvanceReturnState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('lender_advance_return');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            LenderAdvanceClawbackRecorded::class => MessageHeaders::CORRELATION_ID,
            LenderAdvanceRefundedToLender::class => MessageHeaders::CORRELATION_ID,
            LenderAdvanceEndedEarly::class => MessageHeaders::CORRELATION_ID,
            AllocationReversed::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /**
     * A return is recorded on its advance's stream, so it addresses that advance's instance. A
     * reversal names no advance, so every instance in the workflow gets a look and keeps only one
     * its own command caused.
     */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();
        $advance = $message->aggregateRootId();

        if ($payload instanceof AdvanceReturn) {
            return $advance instanceof LenderAdvanceId ? ProcessRoute::scopes($advance->value) : ProcessRoute::none();
        }

        return $payload instanceof AllocationReversed ? ProcessRoute::everyScopeInWorkflow() : ProcessRoute::none();
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        $payload = $message->payload();
        $advance = $message->aggregateRootId();

        if (
            !$payload instanceof AdvanceReturn
            || !$advance instanceof LenderAdvanceId
            || $this->state->hasPlanned($payload->transaction())
        ) {
            return None();
        }

        // The PER-SOURCE bound: what THIS advance allocated. The obligation's total net would
        // let the lender's return reverse a deposit the customer paid themselves.
        return Some(FactRequest::allocatedBy(
            LenderAdvanceSource::of($advance)->key(),
            ...$payload->orders()->toArray(),
        ));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof AdvanceReturn) {
            $this->compensate($input, $payload);
        } elseif ($payload instanceof AllocationReversed) {
            $this->acknowledge($input, $payload);
        }
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet, so it has decided nothing.');
        }

        return $this->reaction;
    }

    /** Never: another return can follow for as long as any of the advance is left. */
    public function isComplete(): bool
    {
        return false;
    }

    public function state(): LenderAdvanceReturnState
    {
        return $this->state;
    }

    private function compensate(ProcessInput $input, AdvanceReturn $return): void
    {
        // `requires()` asks nothing for a return already planned, or one recorded on no advance,
        // so a redelivery finds no answer here and plans nothing again.
        $answered = $this
            ->requires($input->message)
            ->andThen(static fn(FactRequest $request): Option => $input->facts->answer($request))
            ->unwrapOr(null);

        if ($answered === null) {
            return;
        }

        // Answered, so recorded on an advance: `requires()` asked nothing otherwise.
        $advance = Type\instance_of(LenderAdvanceId::class)->assert($input->message->aggregateRootId());

        $targets = Vec\map($answered, $this->state->boundFor(...));
        $returned = $return->returned();
        $reversible = ObligationTargets::total($returned->getCurrency(), ...$targets);
        $reversing = Money::zero($returned->getCurrency());
        $causation = $input->derivedIdentity('lender-advance-return');

        /** @var array<non-empty-string, PendingMovement> $awaiting */
        $awaiting = [];

        /** @var array<non-empty-string, Money> $remaining */
        $remaining = [];

        // Both guards matter. An advance with nothing left allocated has nothing to give back,
        // and a reversal invented for it would be rejected by every stream. A non-positive
        // return is a malformed fact, and planning it would throw inside a message consumer,
        // wedging the saga on an event it can never handle.
        if ($reversible->isPositive() && $returned->isPositive()) {
            $reversing = Money::min($returned, $reversible);

            /** @var array<non-empty-string, ReverseAllocation> $commanded */
            $commanded = [];

            foreach (FundingCompensation::plan(
                LenderAdvanceSource::of($advance),
                $reversing,
                ...$targets,
            ) as $command) {
                $commanded[$command->allocationId->value] = $command;
            }

            // Walk the targets rather than the commands, so each command is paired with its
            // order. Each movement remembers the EXACT obligation and amount commanded, because
            // that is what a reversal fact has to match.
            foreach ($targets as $target) {
                $command = $commanded[$target->allocation->value] ?? null;

                if ($command === null) {
                    continue;
                }

                $this->reaction = $this->reaction()->withCausedCommand($target->allocation, $command, $causation);
                $awaiting[$target->allocation->value] = PendingMovement::of(
                    $target->order,
                    $command->obligation,
                    $command->amount,
                );
                $remaining[$target->allocation->value] = $target->amount->minus($command->amount);
            }
        }

        // One exit for both paths. With nothing commanded nothing is awaited, so the return is
        // announced at once: the lender has taken money no allocation answers for, which an
        // operator has to see, and the shortfall carries the whole return. An early ending
        // also keeps its split, which the announcement reports and nothing here decides on.
        $splits = $return instanceof SplitsReturn ? $return : null;
        $planned = LenderAdvanceState::fresh()->moving(
            $advance,
            $return->transaction(),
            $awaiting,
            $returned,
            $reversing,
            $return->returnedAt(),
            $causation,
            $return->kind(),
            $splits?->undone(),
            $splits?->reason(),
        );
        $this->state = $this->state->planned($advance, $planned, $remaining);
        $this->announceIfSettled($planned);
    }

    /**
     * Acknowledge a reversal only when it is exactly one this saga commanded: from this advance's
     * source, caused by one of its returns, on a stream that return is waiting on, for the same
     * obligation and amount. Every one of those is needed, because two returns on the same advance
     * can reverse the same amount on the same stream.
     */
    private function acknowledge(ProcessInput $input, AllocationReversed $reversed): void
    {
        $allocation = $input->message->aggregateRootId();
        $advance = $this->state->advance->unwrapOr(null);
        $causation = $input->message->header(MessageHeaders::CAUSATION_ID);

        if (
            !$allocation instanceof AllocationId
            || !$advance instanceof LenderAdvanceId
            || !$reversed->source->equals(LenderAdvanceSource::of($advance))
            || !is_string($causation)
        ) {
            return;
        }

        $return = $this->state->causedBy($causation)->unwrapOr(null);
        $movement = $return?->awaiting($allocation->value)->unwrapOr(null);

        if (
            !$return instanceof LenderAdvanceState
            || $movement === null
            || !$movement->matchesExactly($reversed->obligation, $reversed->amount)
        ) {
            return;
        }

        // Dispatch is at-least-once, so the same reversal fact can arrive twice; folding by
        // event id keeps a duplicate from counting the reversal a second time.
        $event = $input->eventId();
        $accounted = $return->account(
            $allocation->value,
            static fn(PendingMovement $pending): PendingMovement => $pending->record(
                $event,
                $reversed->obligation,
                $reversed->amount,
            ),
        );

        $this->state = $this->state->with($accounted);
        $this->announceIfSettled($accounted);
    }

    /** Tell the consumer, but only once every reversal the return depends on has landed. */
    private function announceIfSettled(LenderAdvanceState $return): void
    {
        if (!$return->isResolved()) {
            return;
        }

        // Every return has gone through `moving()`, which records all of these together, so they
        // are invariants here rather than possibilities to branch on.
        if ($return->kind->unwrapOr(null) === AdvanceReturnKind::EarlyEnding) {
            $returned = $return->claimed->expect('a resolved return knows what the lender took back');
            $undone = $return->undone->expect('a resolved early ending knows what it undid');

            $this->reaction = $this->reaction()->withNotification(
                new LenderAdvanceEndingReturned(
                    $return->advance->expect('a resolved return knows its advance'),
                    $return->fact->expect('a resolved return knows its transaction'),
                    $return->accountedOrders(),
                    $returned,
                    $undone,
                    $returned->minus($undone),
                    $return->commanded->expect('a resolved return knows what it reversed'),
                    $return->movedAt->expect('a resolved return knows when it was recorded'),
                    $return->reason->expect('a resolved early ending knows why it ended'),
                ),
            );

            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new LenderAdvanceReturned(
                $return->advance->expect('a resolved return knows its advance'),
                $return->fact->expect('a resolved return knows its transaction'),
                $return->accountedOrders(),
                $return->claimed->expect('a resolved return knows what the lender took back'),
                $return->commanded->expect('a resolved return knows what it reversed'),
                $return->movedAt->expect('a resolved return knows when it was recorded'),
                $return->kind->expect('a resolved return knows its kind'),
            ),
        );
    }
}
