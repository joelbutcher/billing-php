<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds;

use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;

/**
 * The Refunds context's explicit event-name map, merged into the single
 * class-name inflector through {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These `billing.{aggregate}.{event}` names are stable wire/storage identifiers — a PHP
 * class rename must never change them.
 */
final class RefundsEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        RefundRequested::class => 'billing.refund.requested',
        RefundSubmittedToGateway::class => 'billing.refund.submitted_to_gateway',
        RefundSucceeded::class => 'billing.refund.succeeded',
        RefundFailed::class => 'billing.refund.failed',
        RefundReversed::class => 'billing.refund.reversed',
    ];
}
