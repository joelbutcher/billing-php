<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;

/**
 * The serialized event names for the Allocation context, merged into the
 * EventSauce inflector by {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These names are stored with every event, so they are permanent: renaming a PHP
 * class must never change them. Add a new event rather than renaming one.
 */
final class AllocationEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        AllocationOpened::class => 'billing.allocation.opened',
        AllocationRecorded::class => 'billing.allocation.recorded',
        AllocationReversed::class => 'billing.allocation.reversed',
        AllocationOverpaymentDetected::class => 'billing.allocation.overpayment_detected',
        AllocationClosed::class => 'billing.allocation.closed',
    ];
}
