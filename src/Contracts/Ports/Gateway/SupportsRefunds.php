<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * Outbound refunds against a settled charge.
 */
interface SupportsRefunds extends PaymentGateway
{
    /**
     * @param ExternalRef $charge the original charge/collection reference
     * @param Money $amount full or partial refund amount
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function refund(ExternalRef $charge, Money $amount, RefundReason $reason): Result;
}
