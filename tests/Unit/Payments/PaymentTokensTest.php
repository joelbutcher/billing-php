<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MandateReference::class)]
#[CoversClass(PaymentMethodToken::class)]
final class PaymentTokensTest extends TestCase
{
    private function ref(string $type = 'mandate', string $id = 'md-123'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('gocardless'), $type, $id);
    }

    #[Test]
    public function aMandateReferenceHoldsItsGatewayTokenAndNothingElse(): void
    {
        $mandate = new MandateReference($this->ref());

        self::assertTrue($mandate->ref->equals($this->ref()));
    }

    #[Test]
    public function twoMandateReferencesToTheSameTokenAreEqual(): void
    {
        self::assertTrue(new MandateReference($this->ref())->equals(new MandateReference($this->ref())));
    }

    #[Test]
    public function mandateReferencesToDifferentTokensDiffer(): void
    {
        self::assertFalse(new MandateReference($this->ref())->equals(new MandateReference($this->ref(
            'mandate',
            'md-999',
        ))));
    }

    #[Test]
    public function aPaymentMethodTokenHoldsItsGatewayToken(): void
    {
        $token = new PaymentMethodToken($this->ref('payment_method', 'pm-1'));

        self::assertTrue($token->ref->equals($this->ref('payment_method', 'pm-1')));
    }

    #[Test]
    public function twoPaymentMethodTokensToTheSameRefAreEqual(): void
    {
        self::assertTrue(new PaymentMethodToken($this->ref(
            'payment_method',
            'pm-1',
        ))->equals(new PaymentMethodToken($this->ref('payment_method', 'pm-1'))));
    }

    #[Test]
    public function paymentMethodTokensToDifferentRefsDiffer(): void
    {
        self::assertFalse(new PaymentMethodToken($this->ref(
            'payment_method',
            'pm-1',
        ))->equals(new PaymentMethodToken($this->ref('payment_method', 'pm-2'))));
    }
}
