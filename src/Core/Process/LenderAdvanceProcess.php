<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The saga that shares a lender's advance across the orders it pays for. On
 * `billing.lender_advance.funded` it offers the advance to each order's Allocation stream in the
 * order the advance lists them: each is offered what it still owes, and the last takes
 * whatever remains, so Allocation records any excess as an overpayment rather than lose it.
 *
 * One instance per advance, scoped by the advance's id. Everything it needs is on the funded
 * event, so it starts there and remembers nothing from before. It completes once every stream
 * it offered money to has accounted for the whole offer, applied or spilled as an overpayment.
 */
final class LenderAdvanceProcess implements ProcessManager
{
    private LenderAdvanceState $state;

    private ?ProcessReaction $reaction = null;

    public function __construct(?LenderAdvanceState $state = null)
    {
        $this->state = $state ?? LenderAdvanceState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('lender_advance');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            LenderAdvanceFunded::class => MessageHeaders::CORRELATION_ID,
            AllocationRecorded::class => MessageHeaders::CORRELATION_ID,
            AllocationOverpaymentDetected::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /**
     * The funded event is recorded on the advance's own stream, so it addresses exactly that
     * advance's instance. An allocation fact names no advance, so every instance in the
     * workflow gets a look and keeps only what its own advance's source recorded.
     */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();
        $advance = $message->aggregateRootId();

        if ($payload instanceof LenderAdvanceFunded) {
            return $advance instanceof LenderAdvanceId ? ProcessRoute::scopes($advance->value) : ProcessRoute::none();
        }

        $broadcast = $payload instanceof AllocationRecorded || $payload instanceof AllocationOverpaymentDetected;

        return $broadcast ? ProcessRoute::everyScopeInWorkflow() : ProcessRoute::none();
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        $payload = $message->payload();

        if (!$payload instanceof LenderAdvanceFunded) {
            return None();
        }

        // The OUTSTANDING bound: how much of each obligation is still unfunded. Asking for a
        // per-source figure here would plan against money that is already allocated.
        return Some(FactRequest::outstanding(...$payload->orderIds->toArray()));
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof LenderAdvanceFunded) {
            $this->distribute($input, $payload);
        } elseif ($payload instanceof AllocationRecorded) {
            $event = $input->eventId();
            $this->account(
                $input,
                $payload->source,
                static fn(PendingMovement $movement): PendingMovement => $movement->record(
                    $event,
                    $payload->obligation,
                    $payload->amount,
                ),
            );
        } elseif ($payload instanceof AllocationOverpaymentDetected) {
            // Also part of the accounting: the stream processed this advance's offer, it simply
            // had no room for all of it. Ignoring the spill would leave the saga waiting for ever
            // on an obligation that was already full, and would hide that this much of the
            // advance never landed on an order.
            $event = $input->eventId();
            $this->account(
                $input,
                $payload->source,
                static fn(PendingMovement $movement): PendingMovement => $movement->spill($event, $payload->excess),
            );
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
        return $this->state->isResolved();
    }

    public function state(): LenderAdvanceState
    {
        return $this->state;
    }

    private function distribute(ProcessInput $input, LenderAdvanceFunded $funded): void
    {
        $advance = $input->message->aggregateRootId();

        // A redelivered funding has already been shared out.
        if ($this->state->isStarted() || !$advance instanceof LenderAdvanceId) {
            return;
        }

        // The facts must answer the question this saga asked: the right bound, for every order.
        // Anything less under-distributes irrecoverably, because Allocation can cap what it is
        // offered but can never discover what it never was. Nothing is recorded, so the funding
        // is planned again when it is delivered again.
        $targets = $this
            ->requires($input->message)
            ->andThen(static fn(FactRequest $request): Option => $input->facts->answer($request))
            ->unwrapOr(null);

        if ($targets === null) {
            return;
        }

        /** @var array<non-empty-string, AllocateFunding> $commanded */
        $commanded = [];

        foreach (FundingDistribution::plan(
            LenderAdvanceSource::of($advance),
            $funded->amount,
            ...$targets,
        ) as $command) {
            $commanded[$command->allocationId->value] = $command;
        }

        /** @var array<non-empty-string, PendingMovement> $awaiting */
        $awaiting = [];

        // Walk the targets rather than the commands, so each command is paired with the order
        // it belongs to without searching for it. A target the plan skipped, because the
        // advance ran out before it, owes nothing.
        foreach ($targets as $target) {
            $command = $commanded[$target->allocation->value] ?? null;

            if ($command === null) {
                continue;
            }

            $this->reaction = $this->reaction()->withCommand($target->allocation, $command);
            $awaiting[$target->allocation->value] = PendingMovement::of(
                $target->order,
                ObligationRef::forOrder($target->order),
                $command->offered,
            );
        }

        $this->state = $this->state->moving(
            $advance,
            $funded->transactionId,
            $awaiting,
            $funded->amount,
            $funded->amount,
            $funded->fundedAt,
        );
    }

    /**
     * Fold what one Allocation stream did with this advance into that stream's movement.
     * Matched on the stream the fact was recorded on and the source it names, so another
     * funding source's activity on the same obligation is never mistaken for the advance's.
     * Each fact is folded in at most once, by event id, so a redelivered fact neither
     * double-counts nor settles anything early.
     *
     * @param callable(PendingMovement): PendingMovement $accounting
     */
    private function account(ProcessInput $input, FundingSourceRef $source, callable $accounting): void
    {
        $allocation = $input->message->aggregateRootId();
        $advance = $this->state->advance->unwrapOr(null);

        if (
            !$allocation instanceof AllocationId
            || !$advance instanceof LenderAdvanceId
            || !$source->equals(LenderAdvanceSource::of($advance))
        ) {
            return;
        }

        $this->state = $this->state->account($allocation->value, $accounting);
    }
}
