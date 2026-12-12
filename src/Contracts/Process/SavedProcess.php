<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * A successful {@see ProcessStateStore::save()}: the process is now at
 * {@see $version}, and its effects are committed alongside it.
 *
 * The new version is returned rather than assumed, so a runner processing several
 * messages for one process can chain them without re-reading.
 */
final readonly class SavedProcess
{
    public function __construct(
        public ProcessStateKey $key,
        public int $version,
    ) {}
}
