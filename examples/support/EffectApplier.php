<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Closure;
use DomainException;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\EffectKey;
use JoelButcher\Billing\Contracts\Process\ProcessEffect;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use Psl\Iter;
use Psl\Vec;
use ReflectionClass;
use Throwable;

/**
 * Carries out a reaction's effects, in the order the saga recorded them. Each effect key is
 * applied at most once, so re-applying after a crash is safe.
 *
 * Order is kept per process instance: a process's effects wait behind its earlier ones, and
 * different processes are independent. That is what lets a failure stay narrow. An effect that
 * throws a `DomainException` was refused: it recorded nothing and never will, so it counts as
 * done. Anything else is a failure, retried up to `$maxAttempts` times and then parked. A parked
 * effect holds back the rest of its own process until {@see self::retry()}, and every other
 * process keeps applying.
 *
 * Everything here is in memory and synchronous, so a retry follows at once. A production applier
 * keeps attempts, the last error and the parked time on the outbox row, backs off between
 * attempts, and raises an alert when it parks.
 */
final class EffectApplier
{
    /** @var array<string, true> */
    private array $applied = [];

    /** @var array<string, list<ProcessEffect>> effects waiting to be applied, per process key */
    private array $pending = [];

    /** @var array<string, array{effect: string, attempts: int, error: string}> per process key */
    private array $parked = [];

    /** @var array<string, true> process keys being applied right now */
    private array $applying = [];

    /** @var list<string> what was applied, for the example's summary */
    private array $journal = [];

    /**
     * @param Closure(object): void $publish where notifications go: your own event bus
     * @param positive-int $maxAttempts
     */
    public function __construct(
        private readonly CommandHandler $commands,
        private readonly DeadlineScheduler $deadlines,
        private readonly CausationContext $causation,
        private readonly Closure $publish,
        private readonly int $maxAttempts = 3,
    ) {}

    public function apply(ProcessStateKey $process, ProcessReaction $reaction): void
    {
        $key = $process->key();

        // Iterate effects(), never commands()/deadlines()/notifications() separately: a cancel
        // followed by a reschedule is not the same as the reverse.
        $this->pending[$key] = Vec\concat($this->pending[$key] ?? [], Vec\values($reaction->effects()));

        $this->drain($key);
    }

    /**
     * Apply a parked process's effect again, then everything that waited behind it, in order.
     * Returns false if it fails again and stays parked.
     */
    public function retry(ProcessStateKey $process): bool
    {
        $key = $process->key();

        unset($this->parked[$key]);
        $this->drain($key);

        return !Iter\contains_key($this->parked, $key);
    }

    /**
     * What an operator sees: each parked process, the effect it is stuck on, how often it was
     * tried and why it last failed.
     *
     * @return array<string, array{effect: string, attempts: int, error: string}>
     */
    public function parked(): array
    {
        return $this->parked;
    }

    /**
     * How many effects are waiting behind a parked one.
     */
    public function heldBack(ProcessStateKey $process): int
    {
        return (
            Iter\count($this->pending[$process->key()] ?? [])
            - (Iter\contains_key($this->parked, $process->key()) ? 1 : 0)
        );
    }

    /** @return list<string> */
    public function journal(): array
    {
        return $this->journal;
    }

    private function drain(string $key): void
    {
        // Applying a command records events, and a saga handling them may hand this process more
        // effects. They join the queue, and this loop reaches them in turn.
        if (Iter\contains_key($this->parked, $key) || Iter\contains_key($this->applying, $key)) {
            return;
        }

        $this->applying[$key] = true;

        try {
            while (($this->pending[$key] ?? []) !== []) {
                $effect = $this->pending[$key][0];

                if (!$this->applyWithRetries($key, $effect)) {
                    return;
                }

                $this->pending[$key] = Vec\drop($this->pending[$key], 1);
            }

            unset($this->pending[$key]);
        } finally {
            unset($this->applying[$key]);
        }
    }

    private function applyWithRetries(string $key, ProcessEffect $effect): bool
    {
        if (Iter\contains_key($this->applied, $effect->key->value)) {
            return true;
        }

        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                $this->carryOut($effect);
            } catch (DomainException $refusal) {
                $this->journal[] = 'refused ' . self::describe($effect->effect) . ': ' . $refusal->getMessage();
            } catch (Throwable $failure) {
                if ($attempts < $this->maxAttempts) {
                    continue;
                }

                $this->parked[$key] = [
                    'effect' => self::describe($effect->effect),
                    'attempts' => $attempts,
                    'error' => $failure->getMessage(),
                ];
                $this->journal[] = 'parked ' . self::describe($effect->effect);

                return false;
            }

            $this->applied[$effect->key->value] = true;

            return true;
        }
    }

    private function carryOut(ProcessEffect $effect): void
    {
        $instruction = $effect->effect;

        $this->journal[] = match (true) {
            $instruction instanceof AddressedCommand => $this->command($instruction, $effect->key),
            $instruction instanceof ScheduleDeadline => $this->schedule($instruction),
            $instruction instanceof CancelDeadline => $this->cancel($instruction),
            default => $this->notify($instruction),
        };
    }

    /**
     * A caused command must be applied inside CausationContext::within(), so every event it
     * records carries `causation_id` back to the saga that asked for it. A saga that issued a
     * caused command refuses facts without it.
     */
    private function command(AddressedCommand $addressed, EffectKey $key): string
    {
        $addressed->causation->mapOrElse(
            fn() => $this->commands->handle($addressed, $key),
            fn(string $causation) => $this->causation->within($causation, fn() => $this->commands->handle(
                $addressed,
                $key,
            )),
        );

        return self::describe($addressed);
    }

    /**
     * The scheduler hands the DeadlineFired back to the saga, never to an aggregate, so the
     * saga can ignore a firing it has since cancelled.
     */
    private function schedule(ScheduleDeadline $instruction): string
    {
        $this->deadlines->schedule($instruction->id(), $instruction->at, $instruction->firing());

        return self::describe($instruction);
    }

    private function cancel(CancelDeadline $instruction): string
    {
        $this->deadlines->cancel($instruction->id());

        return self::describe($instruction);
    }

    private function notify(object $notification): string
    {
        ($this->publish)($notification);

        return self::describe($notification);
    }

    /**
     * How the journal names an effect, whether it was applied, refused or parked.
     */
    private static function describe(object $instruction): string
    {
        return match (true) {
            $instruction instanceof AddressedCommand => 'command '
                . self::name($instruction->command)
                . ' -> '
                . $instruction->target->toString(),
            $instruction instanceof ScheduleDeadline => 'schedule deadline ' . $instruction->id()->value,
            $instruction instanceof CancelDeadline => 'cancel deadline ' . $instruction->id()->value,
            default => 'notify ' . self::name($instruction),
        };
    }

    private static function name(object $object): string
    {
        return new ReflectionClass($object)->getShortName();
    }
}
