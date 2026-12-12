<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record the network transaction id the scheme issued for this attempt, so later
 * merchant-initiated charges against the same stored credential can chain to it.
 * Issued once and never replaced.
 */
final readonly class RecordNetworkTransaction
{
    public function __construct(
        public ExternalRef $networkTransaction,
    ) {}
}
