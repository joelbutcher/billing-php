<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;

final readonly class MarkPaid
{
    public function __construct(
        public Money $amountAllocated,
    ) {}
}
