<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Success value of a gateway operation: the provider accepted the instruction and
 * issued its own reference for the resource it created or changed.
 *
 * An ack is not a transaction. The outcome (capture, collection, refund settlement)
 * arrives later by webhook, through the provider's {@see GatewayEventTranslator}, so
 * do not record money as moved on the strength of an ack.
 */
final readonly class GatewayAck
{
    public function __construct(
        public ExternalRef $ref,
        public Instant $acknowledgedAt,
    ) {}
}
