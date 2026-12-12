<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use JoelButcher\Billing\Contracts\Ordering\OrderLine;

/**
 * Replace a line on a still-drafted Order with a new priced snapshot carrying
 * the same line id.
 */
final readonly class AdjustOrderLine
{
    public function __construct(
        public OrderLine $line,
    ) {}
}
