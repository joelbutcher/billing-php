<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record a direct-debit collection submitted to the scheme (mandate family).
 */
final readonly class SubmitCollection
{
    public function __construct(
        public ExternalRef $reference,
    ) {}
}
