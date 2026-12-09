<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\DateTime\Instant;

/**
 * Record that an authorization window lapsed unexercised (auth/capture family).
 */
final readonly class ExpireAuthorization
{
    public function __construct(
        public Instant $expiredAt,
    ) {}
}
