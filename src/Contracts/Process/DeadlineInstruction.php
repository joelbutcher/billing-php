<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * A saga's instruction about one timeout, to be applied to the
 * {@see \JoelButcher\Billing\Contracts\Ports\DeadlineScheduler} port by the
 * integration runner.
 *
 * Process managers decide *what* should be timed and *when*; they never hold the
 * scheduler and never read a wall clock — every instant is derived from the
 * instant carried by the event being handled, so a replay produces the same
 * deadlines it produced the first time.
 */
interface DeadlineInstruction
{
    public function id(): DeadlineId;
}
