<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\PaymentGateway;
use JoelButcher\Billing\Contracts\Shared\Provider;
use LogicException;
use Psl\Str;

/**
 * An in-memory {@see GatewayRegistry} for tests: register each fake under the
 * capability interface it serves, then resolve it by capability and provider.
 *
 * ```php
 * $registry = (new SimpleGatewayRegistry())
 *     ->register(SupportsRefunds::class, new FakeRefundGateway(Provider::fromString('acme')));
 * ```
 *
 * Both registering a gateway that does not implement the capability and resolving
 * a pair nothing was registered for throw a `LogicException`: either one is broken
 * wiring in the test, not an outcome to handle.
 */
final class SimpleGatewayRegistry implements GatewayRegistry
{
    /** @var array<class-string<PaymentGateway>, array<non-empty-string, PaymentGateway>> */
    private array $gateways = [];

    /**
     * @template T of PaymentGateway
     *
     * @param class-string<T> $capability
     * @param T $gateway
     */
    public function register(string $capability, PaymentGateway $gateway): self
    {
        if (!$gateway instanceof $capability) {
            throw new LogicException(Str\format(
                'Gateway [%s] does not implement capability [%s].',
                $gateway::class,
                $capability,
            ));
        }

        $this->gateways[$capability][$gateway->provider()->value] = $gateway;

        return $this;
    }

    /**
     * @template T of PaymentGateway
     *
     * @param class-string<T> $capability
     *
     * @return T
     */
    public function forCapability(string $capability, Provider $provider): PaymentGateway
    {
        $gateway = $this->gateways[$capability][$provider->value] ?? null;

        if (!$gateway instanceof $capability) {
            throw new LogicException(Str\format(
                'No gateway registered for capability [%s] and provider [%s].',
                $capability,
                $provider->value,
            ));
        }

        return $gateway;
    }
}
