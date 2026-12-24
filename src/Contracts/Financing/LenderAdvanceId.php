<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies one lender advance's event stream. It is an EventSauce
 * `AggregateRootId`, so you can pass it straight to {@see LenderAdvanceRepository}.
 */
final readonly class LenderAdvanceId extends AggregateRootIdentifier {}
