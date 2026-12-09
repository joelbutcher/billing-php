<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use JoelButcher\Billing\Contracts\Payments\StoredCredential;

/**
 * Instruction for a charge against a stored credential via {@see SupportsRecurring}.
 *
 * A {@see ChargeRequest} plus the scheme context that turns it into a compliant
 * stored-credential transaction: who initiated it, and which earlier transaction the
 * credential was agreed in. Composed rather than flattened so the money half stays one
 * shape — a recurring charge is an ordinary charge that has to say more about itself,
 * not a different kind of charge.
 */
final readonly class RecurringChargeRequest
{
    public function __construct(
        public ChargeRequest $charge,
        public StoredCredential $storedCredential,
    ) {}
}
