<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use JoelButcher\Ledger\Contracts\Shared\Identifier;

/**
 * The name of an external provider — a payment gateway or finance lender
 * (e.g. "acme", "acme_bank", "acme_lender"). Core logic routes by
 * capability, never by branching on this value.
 */
final readonly class Provider extends Identifier {}
