<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies one lender statement's event stream. It is an EventSauce
 * `AggregateRootId`, so you can pass it straight to {@see LenderStatementRepository}.
 */
final readonly class LenderStatementId extends AggregateRootIdentifier {}
