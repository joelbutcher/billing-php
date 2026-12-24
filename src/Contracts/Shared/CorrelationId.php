<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use JoelButcher\Ledger\Contracts\Shared\Identifier;

/**
 * Correlates messages that belong to the same logical flow across aggregates and
 * process managers. Your application attaches it as the `correlation_id` message header.
 */
final readonly class CorrelationId extends Identifier {}
