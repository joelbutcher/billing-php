<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;

final readonly class MarkPartiallyPaid
{
    public function __construct(
        public Money $amountAllocated,
    ) {}
}
