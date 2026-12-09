<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * What {@see AgencyPlacementAggregateRoot::reverse()} did with a reversal it
 * accepted: either it recorded the split just now, or it had already recorded
 * this same transaction and is handing back the split from the first time.
 *
 * Post {@see $split} only when {@see isRedelivery()} is false. A redelivery was
 * posted when it was first recorded, and the ledger throws on a transaction it
 * has already recorded, so skipping it is what makes a redelivered cancellation
 * harmless without an idempotency guard of your own around the posting.
 */
final readonly class AgencyReversalOutcome
{
    private function __construct(
        public AgencyReversalSplit $split,
        private bool $redelivery,
    ) {}

    /** The reversal was decided and recorded by this call. */
    public static function recorded(AgencyReversalSplit $split): self
    {
        return new self($split, false);
    }

    /** The placement had already recorded this transaction; nothing new was recorded. */
    public static function redelivered(AgencyReversalSplit $split): self
    {
        return new self($split, true);
    }

    /** Whether the transaction had already been recorded, so its split is already posted. */
    public function isRedelivery(): bool
    {
        return $this->redelivery;
    }
}
