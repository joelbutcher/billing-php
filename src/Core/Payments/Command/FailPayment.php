<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;

/**
 * Record a decline/failure as a value carrying the provider-neutral error code.
 * Idempotent on the gateway event id.
 */
final readonly class FailPayment
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public GatewayError $error,
        public string $gatewayEventId,
    ) {}
}
