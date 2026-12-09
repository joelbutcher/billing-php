<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record an authorization hold (auth/capture family), fixing the capture ceiling.
 */
final readonly class AuthorizePayment
{
    public function __construct(
        public Money $authorizedAmount,
        public AuthorizationTerms $terms,
        public ExternalRef $authorization,
    ) {}
}
