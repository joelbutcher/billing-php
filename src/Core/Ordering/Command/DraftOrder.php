<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Currency;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Shared\CustomerId;

/**
 * Open a new Order in the Drafted state.
 */
final readonly class DraftOrder
{
    public function __construct(
        public OrderId $orderId,
        public CustomerId $customerId,
        public OrderOrigin $origin,
        public Currency $currency,
    ) {}
}
