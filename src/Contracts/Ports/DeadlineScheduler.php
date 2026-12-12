<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * Time for sagas. The core never owns a scheduler; process managers register and
 * cancel deadlines through this port, and the integration layer delivers the
 * {@see $command} back to the process when the {@see $at} instant is reached.
 */
interface DeadlineScheduler
{
    public function schedule(DeadlineId $id, Instant $at, object $command): void;

    public function cancel(DeadlineId $id): void;
}
