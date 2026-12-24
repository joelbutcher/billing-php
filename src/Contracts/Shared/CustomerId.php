<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use JoelButcher\Ledger\Contracts\Shared\Identifier;

/**
 * Identity of the customer a financial commitment belongs to. Shared by the
 * Ordering, Payments and CustomerBalance contexts.
 */
final readonly class CustomerId extends Identifier {}
