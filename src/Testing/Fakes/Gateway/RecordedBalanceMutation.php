<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * A gateway-held balance movement as received by {@see FakeCustomerBalanceGateway}:
 * which customer, how much, and why. Recorded so top-up / application flows can be
 * asserted independently of the resulting balance.
 */
final readonly class RecordedBalanceMutation
{
    public function __construct(
        public ExternalRef $customer,
        public Money $amount,
        public BalanceReason $reason,
    ) {}
}
