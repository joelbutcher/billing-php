<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

/**
 * Stable names for the semantic EventSauce message headers this package relies on.
 *
 * EventSauce stays authoritative for message identity, aggregate-root identity
 * and version, and recording time. These are the cross-cutting billing headers your
 * integration layer attaches; the core reads them and never invents them.
 */
final class MessageHeaders
{
    public const string TENANT_ID = 'tenant_id';

    public const string CORRELATION_ID = 'correlation_id';

    public const string CAUSATION_ID = 'causation_id';

    public const string PROVIDER = 'provider';

    public const string ACTOR = 'actor';
}
