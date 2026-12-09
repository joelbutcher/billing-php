<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * Two workers tried to advance the same process from the same version, and one lost.
 *
 * This is the expected shape of concurrent redelivery, not a programmer error: at-least-once
 * dispatch plus more than one consumer means two workers can pick up the same message, or two
 * messages for one process, at the same time. It is therefore a value a caller must handle —
 * returned in a `Result` from {@see ProcessStateStore::save()} — rather than an exception that
 * makes retry policy invisible at the call site.
 *
 * The loser must **discard its decision and re-handle from the state that actually
 * won**. Retrying the write would apply a decision made against state that no longer
 * exists, which is how an allocation gets doubled.
 */
final readonly class ConcurrentProcessModification
{
    public function __construct(
        public ProcessStateKey $key,
        public int $expectedVersion,
        public int $actualVersion,
    ) {}

    /**
     * @return non-empty-string
     */
    public function message(): string
    {
        return (
            "Process \"{$this->key->key()}\" was modified concurrently: expected version "
            . "{$this->expectedVersion}, found {$this->actualVersion}."
        );
    }
}
