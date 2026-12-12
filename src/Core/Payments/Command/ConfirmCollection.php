<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Record a scheme-confirmed direct-debit collection. Idempotent on the gateway
 * event id.
 */
final readonly class ConfirmCollection
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public Money $amount,
        public ExternalRef $reference,
        public string $gatewayEventId,
        public Instant $occurredAt,
    ) {}
}
