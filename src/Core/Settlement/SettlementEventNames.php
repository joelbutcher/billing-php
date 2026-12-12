<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement;

use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementLineMatched;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;

/**
 * The explicit event-name map for the Settlement context. Serialized names follow
 * the stable `billing.settlement.*` convention and are wire/storage identifiers: renaming
 * a PHP class must never change them. Merged into the EventSauce inflector via
 * {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 */
final class SettlementEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        SettlementReportIngested::class => 'billing.settlement.report_ingested',
        SettlementLineMatched::class => 'billing.settlement.line_matched',
        SettlementFeeRecorded::class => 'billing.settlement.fee_recorded',
        SettlementPayoutRecorded::class => 'billing.settlement.payout_recorded',
        SettlementDiscrepancyDetected::class => 'billing.settlement.discrepancy_detected',
    ];
}
