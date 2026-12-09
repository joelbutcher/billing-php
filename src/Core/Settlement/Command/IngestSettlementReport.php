<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement\Command;

use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;

/**
 * Ingest a translated gateway settlement report as a new Settlement aggregate and
 * reconcile it against {@see $facts} — the ledger-side facts resolved by the
 * message-aware handler (from a projection) before the domain is invoked.
 */
final readonly class IngestSettlementReport
{
    public function __construct(
        public SettlementId $settlementId,
        public SettlementReport $report,
        public ReconciliationFacts $facts,
    ) {}
}
