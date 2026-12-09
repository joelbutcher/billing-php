<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;

final readonly class MandateReference
{
    public function __construct(
        public ExternalRef $ref,
    ) {}

    public function equals(self $other): bool
    {
        return $other->ref->equals($this->ref);
    }
}
