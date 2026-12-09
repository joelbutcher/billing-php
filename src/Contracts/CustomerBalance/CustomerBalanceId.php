<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies a customer's balance stream. There is one stream per customer, with
 * every currency's sub-balance inside it, so the id carries no currency.
 */
final readonly class CustomerBalanceId extends AggregateRootIdentifier {}
