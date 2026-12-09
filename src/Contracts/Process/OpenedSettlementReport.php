<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;

/**
 * The settlement report a reconciliation saga has opened, and the instant it settled at.
 *
 * The two travel as one value because neither means anything alone: a settlement with no instant
 * cannot date an escalation, and an instant with no settlement cannot say which payout it dates.
 * Held as two independent fields they could be persisted, or restored, one without the other —
 * and a saga restored with only half of its report silently stops escalating. One value makes
 * that half-state unrepresentable.
 */
final readonly class OpenedSettlementReport
{
    public function __construct(
        public SettlementId $settlement,
        public Instant $settledAt,
    ) {}

    /** True when a discrepancy recorded on this settlement belongs to this report. */
    public function isFor(SettlementId $settlement): bool
    {
        return $this->settlement->equals($settlement);
    }
}
