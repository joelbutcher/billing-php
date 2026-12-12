<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use Superscript\Monads\Option\Option;

/**
 * Instruction for a one-shot charge through {@see SupportsInstantCharge::charge()}.
 * Every reference is a gateway-side token; the core never sees a card number.
 */
final readonly class ChargeRequest
{
    /**
     * @param Option<ExternalRef> $customer gateway customer, when the provider models one
     * @param Option<non-empty-string> $description statement/descriptor text
     */
    public function __construct(
        public Money $amount,
        public ExternalRef $paymentMethod,
        public Option $customer,
        public Option $description,
        public IdempotencyKey $idempotencyKey,
    ) {}
}
