<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * A process as the store held it: the rehydrated manager and the {@see $version}
 * it was read at.
 *
 * The version is the compare-and-set token. A runner reads it, decides, and writes
 * back quoting it; if another worker has advanced the process in between, the write
 * is rejected rather than silently overwriting a decision that was already made
 * and possibly already applied.
 */
final readonly class StoredProcess
{
    public function __construct(
        public ProcessManager $process,
        public int $version,
    ) {}
}
