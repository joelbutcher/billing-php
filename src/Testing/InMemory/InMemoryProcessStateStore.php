<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use Closure;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\ProcessEffect;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use LogicException;
use Psl\Vec;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * A {@see ProcessStateStore} held in arrays, for tests and for reading the contract in one place.
 * Nothing survives the PHP process and nothing is concurrent, so it is no production store.
 *
 * It keeps the whole contract:
 *
 * - compare-and-set: {@see self::save()} quotes the version {@see self::load()} reported and
 *   answers `Err(ConcurrentProcessModification)` on a stale one rather than overwriting. A
 *   process that does not exist yet is at {@see self::NEW_PROCESS};
 * - state and effects committed together, the effects into an outbox keyed by `EffectKey`, so
 *   committing a key twice keeps one effect ({@see self::outbox()});
 * - storage partitioned by the whole {@see ProcessStateKey}: type, tenant, workflow and scope.
 *
 * It stores what {@see ProcessManager::state()} returns, never the process object, and rebuilds
 * the process on every load through the `$restore` closure you pass — the same round trip a
 * database store makes. A saga that keeps something outside its state therefore forgets it
 * here too, which is what you want a test to show. Give it the restore half of your saga
 * factory:
 *
 * ```php
 * $store = new InMemoryProcessStateStore($sagas->restore(...));
 * ```
 *
 * The state object is kept as returned, not copied, so it must be immutable, as every shipped
 * saga's state is.
 */
final class InMemoryProcessStateStore implements ProcessStateStore
{
    /** @var array<non-empty-string, array{key: ProcessStateKey, state: object, version: int}> */
    private array $rows = [];

    /** @var array<non-empty-string, ProcessEffect> keyed by `EffectKey` value: an upsert, never an append */
    private array $outbox = [];

    /**
     * @param Closure(ProcessType, object): ProcessManager $restore rebuilds the process stored under a
     *                                                             type from the state it last saved
     */
    public function __construct(
        private readonly Closure $restore,
    ) {}

    /** @return Option<StoredProcess> */
    public function load(ProcessStateKey $key): Option
    {
        $row = $this->rows[$key->key()] ?? null;

        if ($row === null) {
            return None();
        }

        return Some(new StoredProcess(($this->restore)($key->type, $row['state']), $row['version']));
    }

    /**
     * Refuses, as a programmer error, a process whose type is not the key's: its state would be
     * rebuilt as a different saga on the next load.
     *
     * @return Result<SavedProcess, ConcurrentProcessModification>
     */
    public function save(
        ProcessStateKey $key,
        ProcessManager $process,
        int $expectedVersion,
        ProcessReaction $reaction,
    ): Result {
        if (!$process::type()->equals($key->type)) {
            throw new LogicException(
                "A \"{$process::type()->value}\" process cannot be saved under a \"{$key->type->value}\" key.",
            );
        }

        $actual = $this->rows[$key->key()]['version'] ?? self::NEW_PROCESS;

        if ($actual !== $expectedVersion) {
            return Err(new ConcurrentProcessModification($key, $expectedVersion, $actual));
        }

        $version = $expectedVersion + 1;
        $this->rows[$key->key()] = ['key' => $key, 'state' => $process->state(), 'version' => $version];

        foreach ($reaction->effects() as $effect) {
            $this->outbox[$effect->key->value] = $effect;
        }

        return Ok(new SavedProcess($key, $version));
    }

    /**
     * Every scope that has a stored instance under the same type, tenant and workflow as `$like`,
     * in the order each was first saved.
     *
     * This is the query a runner needs for a workflow-wide route, which names no instance: only
     * the store knows which instances exist, including one started by a message that arrived out
     * of order. The contract leaves it out because how you index it is a storage decision.
     *
     * @return list<non-empty-string>
     */
    public function scopesIn(ProcessStateKey $like): array
    {
        $scopes = [];

        foreach ($this->rows as $row) {
            $key = $row['key'];

            if (
                !$key->type->equals($like->type)
                || !$key->tenant->equals($like->tenant)
                || !$key->correlation->equals($like->correlation)
            ) {
                continue;
            }

            $scope = $key->scope->unwrapOr(null);

            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        return $scopes;
    }

    /**
     * Every committed effect, in the order its key was first committed. Each `EffectKey` appears
     * once however many times it was committed.
     *
     * @return list<ProcessEffect>
     */
    public function outbox(): array
    {
        return Vec\values($this->outbox);
    }
}
