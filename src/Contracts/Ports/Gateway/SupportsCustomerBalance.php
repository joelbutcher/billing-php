<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * Crediting, debiting and reading a customer balance that the provider itself holds.
 */
interface SupportsCustomerBalance extends PaymentGateway
{
    /**
     * @param ExternalRef $customer gateway customer reference
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function credit(ExternalRef $customer, Money $amount, BalanceReason $reason): Result;

    /**
     * @param ExternalRef $customer gateway customer reference
     *
     * @return Result<GatewayAck, GatewayError>
     */
    public function debit(ExternalRef $customer, Money $amount, BalanceReason $reason): Result;

    /**
     * Reconciliation read of the provider-held balance.
     *
     * @param ExternalRef $customer gateway customer reference
     *
     * @return Result<Money, GatewayError>
     */
    public function fetch(ExternalRef $customer): Result;
}
