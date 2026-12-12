<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies a {@see LedgerAggregateRoot} stream. Typically one ledger per tenant
 * (tenancy is a message header, never part of this id).
 */
final readonly class LedgerId extends AggregateRootIdentifier {}
