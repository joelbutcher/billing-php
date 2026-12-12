<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * The common root of every payment gateway adapter.
 *
 * It deliberately declares nothing but the provider's name. What a gateway can
 * actually do is expressed by the capability interfaces that extend it —
 * {@see SupportsInstantCharge}, {@see SupportsAuthorizeCapture},
 * {@see SupportsMandates}, {@see SupportsRefunds}, {@see SupportsCustomerBalance}
 * and the rest — and an adapter implements only the ones its provider supports.
 * Code that needs a capability asks the {@see GatewayRegistry} for it by
 * interface, never by checking which provider it is talking to:
 *
 * ```php
 * $gateway = $registry->forCapability(SupportsInstantCharge::class, Provider::fromString('acme'));
 *
 * $gateway->charge($request)->match(
 *     err: fn(GatewayError $error) => $this->recordDecline($error),
 *     ok: fn(GatewayAck $ack) => $this->awaitOutcome($ack->ref),
 * );
 * ```
 *
 * A successful call returns a {@see GatewayAck}: the provider accepted the
 * instruction and issued a reference, not that money moved. The outcome arrives
 * later as a webhook, which the provider's {@see GatewayEventTranslator} turns
 * into core commands.
 */
interface PaymentGateway
{
    /**
     * The provider this adapter speaks to. A registry keys adapters by it, and every
     * reference the adapter returns should name the same provider: a payment is bound
     * to the provider it was initiated against and refuses values from any other.
     */
    public function provider(): Provider;
}
