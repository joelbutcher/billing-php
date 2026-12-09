<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Superscript\Monads\Result\Result;

/**
 * One-shot charges, such as a card or wallet payment. The attempt goes from Initiated,
 * optionally through RequiresAction, to Captured or Failed.
 */
interface SupportsInstantCharge extends PaymentGateway
{
    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function charge(ChargeRequest $request): Result;
}
