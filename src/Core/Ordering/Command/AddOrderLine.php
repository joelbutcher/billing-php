<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use JoelButcher\Billing\Contracts\Ordering\OrderLine;

/**
 * Add a priced line to a still-drafted Order.
 */
final readonly class AddOrderLine
{
    public function __construct(
        public OrderLine $line,
    ) {}
}
