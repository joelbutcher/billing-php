<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record that the gateway needs payer action (3DS/redirect/mandate setup).
 */
final readonly class RequireAction
{
    public function __construct(
        public ExternalRef $reference,
    ) {}
}
