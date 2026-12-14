<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;

/**
 * The serialized event names of a lender statement, merged into the shared inflector by
 * {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These names are stored with every event. Renaming a PHP class must never change
 * them: add a new event rather than renaming one.
 */
final class LenderStatementEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        LenderStatementIngested::class => 'billing.lender_statement.ingested',
        LenderStatementLineMatched::class => 'billing.lender_statement.line_matched',
        LenderStatementDiscrepancyDetected::class => 'billing.lender_statement.discrepancy_detected',
        LenderStatementNetRecorded::class => 'billing.lender_statement.net_recorded',
        LenderStatementNettedToZero::class => 'billing.lender_statement.netted_to_zero',
    ];
}
