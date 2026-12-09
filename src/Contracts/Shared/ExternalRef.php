<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use InvalidArgumentException;

/**
 * An opaque reference to a resource owned by an external provider — a quote,
 * invoice, credit note, charge, mandate or agreement. The core keeps these for
 * the audit trail and for correlation, and never interprets the {@see $id}
 * beyond equality.
 *
 * **Pass the provider's own id, never card or bank details.** References are written
 * into events, and event history cannot be edited. The core cannot tell a token such as
 * `pm_…` from a card number or an account number, so a masked card number or last four
 * digits passed here stays in history for good. Card and bank details stay with the
 * provider; the core holds only the provider's id for them.
 */
final readonly class ExternalRef
{
    public function __construct(
        public Provider $provider,
        public string $type,
        public string $id,
    ) {
        if ($type === '') {
            throw new InvalidArgumentException('An external reference type cannot be empty.');
        }

        if ($id === '') {
            throw new InvalidArgumentException('An external reference id cannot be empty.');
        }
    }

    public function equals(self $other): bool
    {
        return $other->provider->equals($this->provider) && $other->type === $this->type && $other->id === $this->id;
    }
}
