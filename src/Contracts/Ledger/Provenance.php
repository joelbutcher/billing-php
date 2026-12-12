<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use InvalidArgumentException;

/**
 * The origin of a {@see Transaction} fact — which Payment, Refund, Settlement or
 * lender advance produced it. The {@see $reference} is an opaque identifier of
 * the originating aggregate (e.g. a `PaymentId` value); the ledger stores it for
 * audit and never interprets it beyond equality, keeping the Ledger context
 * decoupled from every producing context's identity types.
 */
final readonly class Provenance
{
    /** @var non-empty-string */
    public string $reference;

    public function __construct(
        public ProvenanceType $type,
        string $reference,
    ) {
        if ($reference === '') {
            throw new InvalidArgumentException('A provenance reference cannot be empty.');
        }

        $this->reference = $reference;
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->reference === $this->reference;
    }
}
