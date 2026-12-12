<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * A capture instruction as received by {@see FakeAuthorizeCaptureGateway}: which
 * authorization was captured, and for how much. Recorded so partial/full capture
 * flows can be asserted.
 */
final readonly class RecordedCapture
{
    public function __construct(
        public ExternalRef $authorization,
        public Money $amount,
    ) {}
}
