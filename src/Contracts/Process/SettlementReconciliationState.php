<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a settlement-reconciliation saga remembers: the report it opened, the instant that
 * report settled at, and every discrepancy event it has already escalated.
 *
 * No `TenantId` appears: the tenant lives in the {@see ProcessStateKey}.
 *
 * ## Why the opened report is state and not something to re-derive
 *
 * `billing.settlement.discrepancy_detected` carries no instant of its own, so an escalation is dated
 * by the report it belongs to — and the only place that instant exists is the
 * `billing.settlement.report_ingested` the saga saw earlier. A store that persisted only the
 * escalation record would hand back a saga that had forgotten its report, and every
 * discrepancy delivered after that restart would be left unescalated: the one outcome this
 * saga exists to prevent. So both fields are persisted, and restored together — and the
 * report's settlement and instant are one {@see OpenedSettlementReport}, so a store cannot
 * persist one half of it without the other.
 *
 * ## Why the escalation record is a list of events
 *
 * It is the deduplication memory, keyed by envelope identity rather than by payload — see
 * `Core\Process\SettlementEscalation`. It is never cleared, which is why the saga never
 * completes.
 */
final readonly class SettlementReconciliationState
{
    /**
     * @param Option<OpenedSettlementReport> $report the report this process opened, and when it
     *                                            settled; `None` until `billing.settlement.report_ingested`
     *                                            has been seen
     * @param list<EventId> $escalated the discrepancy events already raised, in order
     */
    public function __construct(
        public Option $report,
        public array $escalated,
    ) {}

    public static function fresh(): self
    {
        return new self(None(), []);
    }

    /**
     * The report is open. The escalation record survives: a redelivered report must not make
     * the saga forget what it has already raised.
     */
    public function opened(SettlementId $settlement, Instant $settledAt): self
    {
        return new self(Some(new OpenedSettlementReport($settlement, $settledAt)), $this->escalated);
    }

    /** Remember that this discrepancy event has been raised, so its redelivery is not. */
    public function raised(EventId $event): self
    {
        return new self($this->report, [...$this->escalated, $event]);
    }

    /**
     * The instant to date a discrepancy recorded on this settlement with — `None` unless it is
     * the report this process opened. Escalating one recorded on a different settlement would
     * attribute it, and date it, wrongly, sending an operator to investigate the wrong payout.
     *
     * @return Option<Instant>
     */
    public function settledAtFor(SettlementId $settlement): Option
    {
        return $this->report->filter(
            static fn(OpenedSettlementReport $open): bool => $open->isFor($settlement),
        )->map(static fn(OpenedSettlementReport $open): Instant => $open->settledAt);
    }
}
