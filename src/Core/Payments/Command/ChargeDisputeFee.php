<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record the scheme's fee for a dispute, charged whether it is won or lost.
 * Idempotent on the gateway event id; more than one may land for one payment,
 * because an escalated case is charged again at each stage.
 */
final readonly class ChargeDisputeFee
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public Money $fee,
        public ExternalRef $reference,
        public string $gatewayEventId,
        public Instant $occurredAt,
    ) {}
}
