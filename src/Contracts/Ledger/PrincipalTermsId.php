<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Identifies the stream that holds one principal's terms. There is one stream
 * per principal, so build it from the principal with {@see self::forPrincipal()}.
 *
 * The value is the principal's name behind a fixed `principal_terms:` prefix, so
 * the stream never shares an aggregate-root id with another in an event store
 * that holds every stream in one table. The prefix is written into stored
 * messages and never changes.
 */
final readonly class PrincipalTermsId extends AggregateRootIdentifier
{
    private const string PREFIX = 'principal_terms:';

    public static function forPrincipal(Provider $principal): self
    {
        return self::fromString(self::PREFIX . $principal->value);
    }
}
