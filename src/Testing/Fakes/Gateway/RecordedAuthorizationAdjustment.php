<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * An increment or a partial reversal as received by {@see FakeAuthorizeCaptureGateway}:
 * which hold was adjusted, and by how much. The two are recorded in separate lists, so
 * the direction is the list rather than a sign on the amount — which keeps the amount
 * strictly positive, as it is on the wire.
 */
final readonly class RecordedAuthorizationAdjustment
{
    public function __construct(
        public ExternalRef $authorization,
        public Money $amount,
    ) {}
}
