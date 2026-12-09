<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use DomainException;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\PaymentProviderPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaymentProviderPolicy::class)]
final class PaymentProviderPolicyTest extends TestCase
{
    #[Test]
    public function assertSameProviderPassesWhenProvidersMatch(): void
    {
        PaymentProviderPolicy::assertSameProvider(Provider::fromString('stripe'), Provider::fromString('stripe'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertSameProviderThrowsNamingBothProvidersWhenTheyDiffer(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'This value belongs to provider gocardless, but the payment was initiated against stripe; '
            . 'a payment stream cannot mix providers.',
        );

        PaymentProviderPolicy::assertSameProvider(Provider::fromString('stripe'), Provider::fromString('gocardless'));
    }

    #[Test]
    public function assertMethodProviderMatchesPassesWhenProvidersMatch(): void
    {
        PaymentProviderPolicy::assertMethodProviderMatches(
            Provider::fromString('stripe'),
            Provider::fromString('stripe'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertMethodProviderMatchesThrowsWhenTheTokenBelongsToAnotherProvider(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The payment method token belongs to a different provider than the payment is initiated against; '
            . 'a payment stream cannot mix providers.',
        );

        PaymentProviderPolicy::assertMethodProviderMatches(
            Provider::fromString('stripe'),
            Provider::fromString('gocardless'),
        );
    }
}
