<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;

/**
 * A settlement report and the ledger disagree, and a human needs to look.
 *
 * The outbound half of the reconciliation control the Settlement context exists for:
 * the discrepancy is **raised, never resolved**. Nothing in this package nets it off,
 * writes it back or lets it decay — the process escalates it exactly once per
 * distinct disagreement and stops, and the consumer decides what escalation
 * means (a ticket, a page, a finance-team queue).
 *
 * It carries the whole {@see SettlementDiscrepancy}, which for an unmatched line
 * means the full report line: no line is ever summarised away, so the investigation
 * never has to go back to the raw report.
 *
 * {@see $detectedBy} is the identity of the `billing.settlement.discrepancy_detected` event
 * behind it. That is what makes this alert deduplicable end to end — including for
 * the consumer, which may itself receive it more than once — without falling back on
 * payload comparison, which would conflate two real disagreements that happen to
 * look alike.
 */
final readonly class SettlementDiscrepancyEscalated
{
    public function __construct(
        public SettlementId $settlement,
        public EventId $detectedBy,
        public SettlementDiscrepancy $discrepancy,
        public Instant $detectedAt,
    ) {}

    /** How the report and the ledger disagree — the routing key for an alert. */
    public function kind(): SettlementDiscrepancyKind
    {
        return $this->discrepancy->kind;
    }
}
