<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use LogicException;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Iter;

/**
 * Everything one handled message made a process manager decide — the saga's whole
 * output surface.
 *
 * A saga coordinates; it does not act. It never writes to another aggregate, never
 * holds a repository, never dispatches: it accumulates
 *
 * - commands — instructions for aggregates (`SuspendSettlement`,
 *   `AllocateFunding`, `ReverseAllocation`, …), including the *compensating*
 *   commands that stand in for a rollback the core never performs;
 * - deadline instructions — to be applied to the `DeadlineScheduler` port;
 * - notifications — outbound business facts consumers subscribe to.
 *
 * The runner drains and applies them, which keeps the core bus-agnostic: no second
 * event bus, no command dispatcher abstraction.
 *
 * ## One ordered list, every entry keyed
 *
 * Effects live in a single sequence because their relative order is
 * load-bearing: cancelling a payment deadline and then scheduling its
 * replacement is not the same as doing it the other way round. Separate per-kind
 * lists would silently lose that.
 *
 * Each entry carries an {@see EffectKey} minted here — never by the handler — from
 * the process identity, the event id and the entry's ordinal. Because all three
 * are inputs, re-handling the same event yields byte-identical keys, which is what
 * lets an applier be idempotent about work it may already have done.
 *
 * Immutable: every `with*` returns a new reaction, so a partially-decided reaction
 * can never leak out of a saga mid-decision.
 */
final readonly class ProcessReaction
{
    /**
     * @param list<ProcessEffect> $effects
     */
    private function __construct(
        private ProcessStateKey $process,
        private EventId $event,
        private array $effects,
    ) {}

    /** The empty reaction for one process handling one event. */
    public static function forEvent(ProcessStateKey $process, EventId $event): self
    {
        return new self($process, $event, []);
    }

    public function withCommand(AggregateRootId $target, object $command): self
    {
        return $this->with(AddressedCommand::of($target, $command));
    }

    /**
     * Issue a command whose resulting facts must name {@see $causation} before this saga will accept
     * them — for the cases where a fact's own content cannot prove which command produced it. See
     * {@see AddressedCommand::causedBy()}.
     *
     * @param non-empty-string $causation
     */
    public function withCausedCommand(AggregateRootId $target, object $command, string $causation): self
    {
        return $this->with(AddressedCommand::causedBy($target, $command, $causation));
    }

    /**
     * Arm a timeout. Its firing is delivered back to THIS process, never straight to an
     * aggregate, so the saga can reject a stale or duplicate firing before acting.
     */
    public function withScheduledDeadline(DeadlineId $deadline, Instant $at): self
    {
        return $this->with(ScheduleDeadline::of($this->process, $deadline, $at));
    }

    public function withCancelledDeadline(DeadlineId $deadline): self
    {
        return $this->with(CancelDeadline::of($deadline));
    }

    /**
     * The union stays open on purpose — consumers publish their own notification types, and
     * requiring a core marker interface would couple them to this package. But the two closed
     * kinds must be rejected: classification happens by `instanceof` at drain time, so a command
     * passed here would be excluded from {@see self::notifications()}, returned by
     * {@see self::commands()} and dispatched to an aggregate by the runner. The saga would have
     * said "publish a fact" and the runner would move money.
     */
    public function withNotification(object $notification): self
    {
        if ($notification instanceof AddressedCommand || $notification instanceof DeadlineInstruction) {
            throw new LogicException(
                'A command or deadline instruction cannot be recorded as a notification: it would be '
                . 'reclassified and applied instead of published.',
            );
        }

        return $this->with($notification);
    }

    /**
     * Every effect, keyed, in the order the saga decided them. This is what a
     * runner applies.
     *
     * @return VectorInterface<ProcessEffect>
     */
    public function effects(): VectorInterface
    {
        return new Vector($this->effects);
    }

    /**
     * @return list<AddressedCommand>
     */
    public function commands(): array
    {
        /** @var list<AddressedCommand> $commands */
        $commands = [];

        foreach ($this->effects as $effect) {
            if (!$effect->effect instanceof AddressedCommand) {
                continue;
            }

            $commands[] = $effect->effect;
        }

        return $commands;
    }

    /**
     * @return list<DeadlineInstruction>
     */
    public function deadlines(): array
    {
        /** @var list<DeadlineInstruction> $deadlines */
        $deadlines = [];

        foreach ($this->effects as $effect) {
            if (!$effect->effect instanceof DeadlineInstruction) {
                continue;
            }

            $deadlines[] = $effect->effect;
        }

        return $deadlines;
    }

    /**
     * Everything that is neither a command nor a deadline: the outbound business
     * facts a consumer subscribes to.
     *
     * @return list<object>
     */
    public function notifications(): array
    {
        /** @var list<object> $notifications */
        $notifications = [];

        foreach ($this->effects as $effect) {
            if ($effect->effect instanceof AddressedCommand || $effect->effect instanceof DeadlineInstruction) {
                continue;
            }

            $notifications[] = $effect->effect;
        }

        return $notifications;
    }

    /**
     * True when the message changed nothing — the shape of an idempotent
     * redelivery.
     */
    public function isEmpty(): bool
    {
        return $this->effects === [];
    }

    private function with(object $effect): self
    {
        $key = EffectKey::of($this->process, $this->event, Iter\count($this->effects));

        return new self($this->process, $this->event, [...$this->effects, new ProcessEffect($key, $effect)]);
    }
}
