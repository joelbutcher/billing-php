<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Void an authorization before capture (auth/capture family).
 */
final readonly class VoidAuthorization
{
    public function __construct(
        public ExternalRef $authorization,
    ) {}
}
