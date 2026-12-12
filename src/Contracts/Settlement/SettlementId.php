<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identity of a Settlement aggregate root. One settlement is created per ingested
 * gateway payout/settlement report; it owns the reconciliation of that report's
 * lines against known Transactions and is the provenance reference on every Fee
 * and Payout {@see \JoelButcher\Billing\Contracts\Ledger\Transaction} it produces.
 */
final readonly class SettlementId extends AggregateRootIdentifier {}
