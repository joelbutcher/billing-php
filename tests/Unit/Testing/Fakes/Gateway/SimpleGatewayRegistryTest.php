<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use JoelButcher\Billing\Testing\Fakes\Gateway\SimpleGatewayRegistry;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SimpleGatewayRegistryTest extends TestCase
{
    #[Test]
    public function itResolvesTheCapabilityInstanceRegisteredForAProvider(): void
    {
        $stripe = new FakeInstantChargeGateway(Provider::fromString('stripe'));
        $registry = new SimpleGatewayRegistry()->register(SupportsInstantCharge::class, $stripe);

        self::assertSame($stripe, $registry->forCapability(
            SupportsInstantCharge::class,
            Provider::fromString('stripe'),
        ));
    }

    #[Test]
    public function differentProvidersResolveIndependentlyUnderTheSameCapability(): void
    {
        $stripe = new FakeInstantChargeGateway(Provider::fromString('stripe'));
        $adyen = new FakeInstantChargeGateway(Provider::fromString('adyen'));
        $registry = new SimpleGatewayRegistry()
            ->register(SupportsInstantCharge::class, $stripe)
            ->register(SupportsInstantCharge::class, $adyen);

        self::assertSame($adyen, $registry->forCapability(SupportsInstantCharge::class, Provider::fromString('adyen')));
    }

    #[Test]
    public function requestingACapabilityAProviderDoesNotSupportIsProgrammerError(): void
    {
        $registry = new SimpleGatewayRegistry()->register(
            SupportsInstantCharge::class,
            new FakeInstantChargeGateway(Provider::fromString('stripe')),
        );

        $this->expectException(LogicException::class);

        $registry->forCapability(SupportsRefunds::class, Provider::fromString('stripe'));
    }

    #[Test]
    public function requestingAnUnknownProviderIsProgrammerError(): void
    {
        $registry = new SimpleGatewayRegistry()->register(
            SupportsInstantCharge::class,
            new FakeInstantChargeGateway(Provider::fromString('stripe')),
        );

        $this->expectException(LogicException::class);

        $registry->forCapability(SupportsInstantCharge::class, Provider::fromString('adyen'));
    }

    #[Test]
    public function registeringAGatewayUnderACapabilityItDoesNotImplementIsProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        new SimpleGatewayRegistry()->register(
            SupportsRefunds::class,
            new FakeInstantChargeGateway(Provider::fromString('stripe')),
        );
    }
}
