<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\DateTime\Instant;

/**
 * Place a drafted Order, freezing pricing and fixing the amount due.
 */
final readonly class PlaceOrder
{
    public function __construct(
        public Instant $placedAt,
    ) {}
}
