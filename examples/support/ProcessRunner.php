<?php

declare(strict_types=1);

/*
 * A reference process runner. Its collaborators sit beside it: SagaFactory.php builds and
 * rebuilds the sagas, ReadModel.php answers their fact requests, EffectApplier.php carries out
 * what they decide, and CommandHandler.php turns an addressed command into an aggregate call.
 * State lives in the package's InMemoryProcessStateStore.
 *
 * Sagas decide and never act, so something has to run them. This is the smallest loop that
 * does it properly:
 *
 *   correlate -> route -> load -> resolve facts -> handle -> save (state + effects) -> apply
 *
 * It is written for reading, not for production: it is synchronous, it keeps its read model in
 * arrays, and it applies effects straight after saving rather than relaying them from a durable
 * outbox. docs/integration.md describes what a production runner adds, including the failure
 * policy ("When something keeps failing") that EffectApplier.php shows in miniature.
 */

namespace JoelButcher\Billing\Examples\Support;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use JoelButcher\Billing\Testing\InMemory\InMemoryProcessStateStore;
use LogicException;
use Psl\Vec;

require_once __DIR__ . '/SagaDefinition.php';
require_once __DIR__ . '/SagaFactory.php';
require_once __DIR__ . '/ReadModel.php';
require_once __DIR__ . '/EffectApplier.php';
require_once __DIR__ . '/CommandHandler.php';

final class ProcessRunner implements MessageConsumer
{
    public function __construct(
        private readonly SagaFactory $sagas,
        private readonly InMemoryProcessStateStore $store,
        private readonly ReadModel $facts,
        private readonly EffectApplier $effects,
        private readonly int $maxAttempts = 3,
    ) {}

    public function handle(Message $message): void
    {
        foreach ($this->sagas->classes() as $class) {
            // Correlate: does this saga subscribe to this event type, and on which header?
            $header = $class::correlateBy()[$message->payload()::class] ?? null;

            if ($header === null) {
                continue;
            }

            foreach ($this->keysFor($class, $message, $header) as $key) {
                $this->run($key, $message, 1);
            }
        }
    }

    /**
     * Route: which instances of the workflow does this message reach?
     *
     * @param class-string<ProcessManager> $class
     * @param non-empty-string             $header
     *
     * @return list<ProcessStateKey>
     */
    private function keysFor(string $class, Message $message, string $header): array
    {
        $route = $class::route($message);

        // Tenant and correlation come from headers, never from the payload.
        $workflow = MessageCorrelation::keyFor($class::type(), $message, $header);

        return match ($route->kind) {
            ProcessRouteKind::None => [],
            ProcessRouteKind::Unscoped => [$workflow],
            ProcessRouteKind::Scoped => Vec\map($route->scopes, $workflow->withScope(...)),
            // The message names no instance, so every live one gets it and decides for itself
            // whether it is concerned.
            ProcessRouteKind::Workflow => Vec\map($this->store->scopesIn($workflow), $workflow->withScope(...)),
        };
    }

    private function run(ProcessStateKey $key, Message $message, int $attempt): void
    {
        // Load, or start fresh through the factory so a windowed saga gets its window.
        $stored = $this->store->load($key);
        $process = $stored->mapOrElse(
            fn(): ProcessManager => $this->sagas->fresh($key->type),
            static fn(StoredProcess $saved): ProcessManager => $saved->process,
        );
        $version = $stored->mapOrElse(
            static fn(): int => ProcessStateStore::NEW_PROCESS,
            static fn(StoredProcess $saved): int => $saved->version,
        );

        // A completed saga is finished for good; nothing may revive it.
        if ($process->isComplete()) {
            return;
        }

        // Resolve exactly the facts the saga asked for, before it handles anything.
        $facts = $process->requires($message)->mapOrElse(
            static fn(): ProcessFacts => ProcessFacts::none(),
            fn(FactRequest $request): ProcessFacts => $this->facts->resolve($request),
        );

        $process->handle(new ProcessInput($key, $message, $facts));
        $reaction = $process->reaction();

        // Save state and effects together, then apply. Losing the race means another worker
        // moved this saga first: throw this decision away and handle again from its state.
        $this->store->save($key, $process, $version, $reaction)->match(
            function (ConcurrentProcessModification $clash) use ($key, $message, $attempt): void {
                if ($attempt >= $this->maxAttempts) {
                    throw new LogicException($clash->message());
                }

                $this->run($key, $message, $attempt + 1);
            },
            fn(SavedProcess $saved) => $this->effects->apply($key, $reaction),
        );
    }
}
