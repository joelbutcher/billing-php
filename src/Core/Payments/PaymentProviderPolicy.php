<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use DomainException;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Provider-consistency guards for a Payment attempt. A payment is bound to the
 * single provider it was initiated against, so every gateway-sourced value, and the
 * payment-method token it starts with, must come from that same provider. Each
 * method throws a `DomainException` on a mismatch.
 */
final class PaymentProviderPolicy
{
    public static function assertSameProvider(Provider $expected, Provider $actual): void
    {
        if (!$actual->equals($expected)) {
            throw new DomainException(
                "This value belongs to provider {$actual->value}, but the payment was initiated against "
                . "{$expected->value}; a payment stream cannot mix providers.",
            );
        }
    }

    public static function assertMethodProviderMatches(Provider $paymentProvider, Provider $methodProvider): void
    {
        if (!$methodProvider->equals($paymentProvider)) {
            throw new DomainException(
                'The payment method token belongs to a different provider than the payment is initiated against; '
                . 'a payment stream cannot mix providers.',
            );
        }
    }
}
