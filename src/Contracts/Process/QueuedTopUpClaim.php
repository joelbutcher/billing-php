<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\Some;

/**
 * A later claim on a top-up that arrived while an earlier episode was still waiting for
 * its balance to answer, held by {@see PrepaymentChargebackState} until that episode ends.
 *
 * The payment's own facts can run ahead of the balance's: a dispute can be won and the
 * payment disputed again before the balance has acknowledged the restoration. The later
 * claim, and its resolution if that arrives too, wait here in order rather than being lost.
 */
final readonly class QueuedTopUpClaim
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param Option<non-empty-string> $resolution the gateway event id of its `billing.payment.dispute_resolved`
     * @param Option<DisputeOutcome> $outcome which way the scheme decided
     */
    public function __construct(
        public Money $claim,
        public string $dispute,
        public Option $resolution = new None(),
        public Option $outcome = new None(),
    ) {}

    /**
     * @param non-empty-string $resolution
     */
    public function resolved(DisputeOutcome $outcome, string $resolution): self
    {
        return new self($this->claim, $this->dispute, Some($resolution), Some($outcome));
    }
}
