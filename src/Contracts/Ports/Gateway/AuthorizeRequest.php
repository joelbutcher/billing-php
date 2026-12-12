<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use Superscript\Monads\Option\Option;

/**
 * Instruction to place an authorization hold through
 * {@see SupportsAuthorizeCapture::authorize()}. Capture, void and expiry are driven
 * later by {@see \JoelButcher\Billing\Core\Process\AuthCaptureProcess} against the
 * acked authorization reference.
 */
final readonly class AuthorizeRequest
{
    /**
     * @param Option<ExternalRef> $customer gateway customer, when the provider models one
     * @param Option<Instant> $captureBy intended capture deadline, when known at authorization time
     * @param Option<non-empty-string> $description statement/descriptor text
     */
    public function __construct(
        public Money $amount,
        public ExternalRef $paymentMethod,
        public Option $customer,
        public Option $captureBy,
        public Option $description,
        public IdempotencyKey $idempotencyKey,
    ) {}
}
