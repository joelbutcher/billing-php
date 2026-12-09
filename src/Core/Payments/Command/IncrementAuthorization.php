<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Raise a live authorization hold by a further amount. Additive: the command names what
 * to add, never the new total.
 */
final readonly class IncrementAuthorization
{
    public function __construct(
        public Money $additionalAmount,
        public ExternalRef $authorization,
    ) {}
}
