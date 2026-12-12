<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * A stored payment instrument (card, wallet, bank account) held as a gateway
 * token only — the core never sees raw PANs. A typed wrapper over the opaque
 * {@see ExternalRef} the gateway issued, so a payment method can never be
 * confused with an arbitrary external reference.
 */
final readonly class PaymentMethodToken
{
    public function __construct(
        public ExternalRef $ref,
    ) {}

    public function equals(self $other): bool
    {
        return $other->ref->equals($this->ref);
    }
}
