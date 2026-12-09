<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * Handing back part of a hold while leaving the rest of it in place.
 *
 * Distinct from {@see SupportsAuthorizeCapture::void()}, which releases the hold
 * entirely and ends the attempt. A partial reversal returns undrawn head-room to the
 * cardholder's available balance — the residual after a partial capture, rather than
 * leaving it held until the authorization lapses — and is a capability in its own right
 * because many providers support voiding and not this.
 */
interface SupportsAuthorizationReversal extends PaymentGateway
{
    /**
     * @param ExternalRef $authorization the acked authorization reference
     * @param Money $amount how much of the undrawn hold to release
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function reverseAuthorization(ExternalRef $authorization, Money $amount): Result;
}
