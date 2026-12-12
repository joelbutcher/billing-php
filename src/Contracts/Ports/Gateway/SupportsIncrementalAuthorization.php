<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * Raising a hold that is already in place, without releasing and re-placing it.
 *
 * A separate capability from {@see SupportsAuthorizeCapture} because plenty of
 * providers and card programmes offer two-phase auth/capture and no increment at all.
 * A flow that needs to grow an estimate — hotel stays, car hire, fuel — must ask for
 * this capability rather than assume the auth/capture one implies it, and must never
 * decide by looking at the provider's name.
 *
 * The domain's matching command is `incrementAuthorization()`, which is additive: the
 * amount here is what to ADD, never the new total.
 */
interface SupportsIncrementalAuthorization extends PaymentGateway
{
    /**
     * @param ExternalRef $authorization the acked authorization reference
     * @param Money $additionalAmount how much to add to the existing hold
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function incrementAuthorization(ExternalRef $authorization, Money $additionalAmount): Result;
}
