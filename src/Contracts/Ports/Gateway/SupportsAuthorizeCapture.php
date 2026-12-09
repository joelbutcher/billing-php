<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * Two-phase authorize-then-capture, with partial capture and voiding. Authorization
 * expiry deadlines are handled by {@see \JoelButcher\Billing\Core\Process\AuthCaptureProcess},
 * not by the adapter.
 */
interface SupportsAuthorizeCapture extends PaymentGateway
{
    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function authorize(AuthorizeRequest $request): Result;

    /**
     * @param ExternalRef $authorization the acked authorization reference
     * @param Money $amount full or partial capture amount
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function capture(ExternalRef $authorization, Money $amount): Result;

    /**
     * @param ExternalRef $authorization the acked authorization reference
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function void(ExternalRef $authorization): Result;
}
