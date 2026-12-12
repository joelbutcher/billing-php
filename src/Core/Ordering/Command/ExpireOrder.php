<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\DateTime\Instant;

/**
 * Expire a placed Order whose payment deadline passed unfunded.
 */
final readonly class ExpireOrder
{
    public function __construct(
        public Instant $expiredAt,
    ) {}
}
