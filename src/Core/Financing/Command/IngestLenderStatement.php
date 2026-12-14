<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;

/**
 * Ingest a translated lender statement as a new LenderStatement aggregate and reconcile
 * it against {@see $facts}, the lender facts the ledger already holds, which the
 * message-aware handler resolves (from a projection) before the domain is invoked.
 *
 * The id of the net transaction comes in with the command rather than being generated
 * inside the domain, so reconciliation stays pure and a redelivered command books the
 * same net under the same id.
 */
final readonly class IngestLenderStatement
{
    public function __construct(
        public LenderStatementId $statementId,
        public LenderStatementReport $report,
        public TransactionId $netTransactionId,
        public LenderStatementFacts $facts,
    ) {}
}
