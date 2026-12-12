<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;

/**
 * Record how a dispute ended — won, and the money comes back; or lost, and the
 * attempt is over with the money gone. Idempotent on the gateway event id.
 */
final readonly class ResolveDispute
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public DisputeOutcome $outcome,
        public string $gatewayEventId,
    ) {}
}
