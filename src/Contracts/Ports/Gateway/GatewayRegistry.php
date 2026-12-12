<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Finds the adapter that offers a capability for a given provider.
 *
 * Ask by capability interface, never by checking which provider you have: the
 * returned adapter is typed as the capability you asked for. A missing registration
 * is broken wiring, not an expected outcome, so an implementation should throw
 * rather than return a value the caller must check.
 *
 * ```php
 * $gateway = $registry->forCapability(SupportsRefunds::class, Provider::fromString('acme'));
 * $gateway->refund($chargeRef, $amount, RefundReason::CustomerRequest);
 * ```
 */
interface GatewayRegistry
{
    /**
     * @template T of PaymentGateway
     *
     * @param class-string<T> $capability
     *
     * @return T
     */
    public function forCapability(string $capability, Provider $provider): PaymentGateway;
}
