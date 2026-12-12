<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;

/**
 * Apply an order-level discount snapshot to a still-drafted Order.
 */
final readonly class ApplyDiscount
{
    public function __construct(
        public DiscountSnapshot $discount,
    ) {}
}
