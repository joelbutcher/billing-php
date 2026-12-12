<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Hand back part of an authorization hold without ending the attempt — distinct from
 * {@see VoidAuthorization}, which releases the whole hold and is terminal.
 */
final readonly class ReverseAuthorization
{
    public function __construct(
        public Money $amount,
        public ExternalRef $authorization,
    ) {}
}
