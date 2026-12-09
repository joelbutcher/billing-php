<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Superscript\Monads\Result\Result;

/**
 * Direct-debit collection against an established mandate. Asynchronous by
 * nature: Submitted → Confirmed | Failed arrives via webhooks (possibly days
 * later, including post-confirmation indemnity claims).
 */
interface SupportsMandates extends PaymentGateway
{
    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function collect(CollectionRequest $request): Result;
}
