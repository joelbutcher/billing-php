<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use JoelButcher\Billing\Contracts\Ordering\LineId;

/**
 * Remove a line from a still-drafted Order.
 */
final readonly class RemoveOrderLine
{
    public function __construct(
        public LineId $lineId,
    ) {}
}
