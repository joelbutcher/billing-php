<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use JoelButcher\Billing\Contracts\Payments\MandateReference;

/**
 * Attach a mandate reference as a gateway token.
 */
final readonly class AttachMandateReference
{
    public function __construct(
        public MandateReference $mandate,
    ) {}
}
