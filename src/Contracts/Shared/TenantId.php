<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use JoelButcher\Ledger\Contracts\Shared\Identifier;

/**
 * The tenant a message belongs to.
 *
 * A tenant id never appears in aggregate state or an event payload. It travels only as the
 * `tenant_id` message header ({@see MessageHeaders::TENANT_ID}), so there is exactly one place
 * to read it from and no payload field that could disagree with it.
 */
final readonly class TenantId extends Identifier
{
    /**
     * The fixed tenant for an application that has only one. Use it rather than inventing a
     * value, so every message still carries a `tenant_id` header.
     */
    public static function single(): self
    {
        return new self('single-tenant');
    }
}
