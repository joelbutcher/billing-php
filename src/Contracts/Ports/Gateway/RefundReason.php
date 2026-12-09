<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

/**
 * Provider-neutral reason attached to an outbound refund instruction. Adapters
 * map these onto whatever taxonomy the provider requires.
 */
enum RefundReason: string
{
    case CustomerRequest = 'customer_request';
    case Duplicate = 'duplicate';
    case Fraudulent = 'fraudulent';
    case OrderCancelled = 'order_cancelled';
    case Goodwill = 'goodwill';
    case Other = 'other';
}
