<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

/**
 * Where your runner keeps saga state between messages. You implement this port.
 *
 * It is a compare-and-set store: {@see self::load()} reports the version it read, and
 * {@see self::save()} refuses to write if another worker has advanced the process since.
 * The save also commits the reaction's keyed effects in the same transaction as the
 * state (a transactional outbox), so a crash can never leave a decision without its
 * effects, or effects without the decision. Partition storage by the whole
 * {@see ProcessStateKey}, including its {@see ProcessType} and tenant.
 *
 * Keep a process's state once it is complete, or at least a marker that its key completed,
 * and load it like any other: a key the store has forgotten loads as `None`, and the fresh
 * process the runner then builds would take a redelivered starting message as a new flow.
 *
 * ```php
 * $stored = $store->load($key);
 * $process = $stored->mapOr($freshProcess, fn(StoredProcess $s) => $s->process);
 * $version = $stored->mapOr(ProcessStateStore::NEW_PROCESS, fn(StoredProcess $s) => $s->version);
 *
 * $process->handle(new ProcessInput($key, $message, $facts));
 *
 * $store->save($key, $process, $version, $process->reaction())->match(
 *     err: fn(ConcurrentProcessModification $lost) => $this->rehandle($message),
 *     ok: fn(SavedProcess $saved) => $saved,
 * );
 * ```
 */
interface ProcessStateStore
{
    /** The version a process that does not exist yet is written at. */
    public const int NEW_PROCESS = 0;

    /**
     * `None` means this workflow has no such process yet, which is the ordinary path
     * for a starting event: the runner instantiates a fresh one and saves it at
     * {@see self::NEW_PROCESS}.
     *
     * @return Option<StoredProcess>
     */
    public function load(ProcessStateKey $key): Option;

    /**
     * Persist the advanced process, and — in the same transaction — whatever it decided.
     *
     * Effects are committed keyed by {@see EffectKey}, as an upsert: committing a key
     * that is already recorded must not add a second copy of it. That is what makes
     * re-handling after a crash safe, because a re-handle reproduces the same keys.
     *
     * @param int $expectedVersion the version {@see self::load()} reported, or
     *                             {@see self::NEW_PROCESS} for a process being created
     * @param ProcessReaction $reaction the effects to commit alongside the state, so a crash can
     *                                  never separate the decision from its record
     *
     * @return Result<SavedProcess, ConcurrentProcessModification> `Err` when another worker
     *         advanced this process first; the caller must discard its decision and re-handle
     *         from the state that won
     */
    public function save(
        ProcessStateKey $key,
        ProcessManager $process,
        int $expectedVersion,
        ProcessReaction $reaction,
    ): Result;
}
