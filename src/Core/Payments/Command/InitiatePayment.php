<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

/**
 * Open a new Payment attempt against a gateway. Funds an Order unless standalone.
 */
final readonly class InitiatePayment
{
    /**
     * @param Option<OrderId> $orderId
     * @param Option<PaymentMethodToken> $paymentMethod
     * @param Option<StoredCredential> $storedCredential required for the recurring family, refused for the
     *                                                   non-card ones
     */
    public function __construct(
        public PaymentId $paymentId,
        public MethodFamily $family,
        public Money $amount,
        public Provider $provider,
        public Option $orderId,
        public Option $paymentMethod,
        public Option $storedCredential = new None(),
    ) {}
}
