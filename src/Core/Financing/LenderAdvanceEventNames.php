<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;

/**
 * The serialized event names of a lender advance, merged into the shared inflector by
 * {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These names are stored with every event. Renaming a PHP class must never change
 * them: add a new event rather than renaming one.
 */
final class LenderAdvanceEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        LenderAdvanceFunded::class => 'billing.lender_advance.funded',
        LenderAdvanceCommissionRecorded::class => 'billing.lender_advance.commission_recorded',
        LenderAdvanceCommissionClawbackRecorded::class => 'billing.lender_advance.commission_clawback_recorded',
        LenderAdvanceClawbackRecorded::class => 'billing.lender_advance.clawback_recorded',
        LenderAdvanceRefundedToLender::class => 'billing.lender_advance.refunded_to_lender',
        LenderAdvanceEndedEarly::class => 'billing.lender_advance.ended_early',
    ];
}
