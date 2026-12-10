<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

/**
 * The lifecycle state of a Refund — the outbound sibling of a Payment.
 *
 * Requested → SubmittedToGateway → Succeeded | Failed, and Succeeded → Reversed when
 * the provider fails a gateway refund it had reported as succeeded. {@see Failed} and
 * {@see Reversed} are terminal: a refund records no further state once it reaches
 * either. A succeeded refund to the customer balance allows no further transition
 * either, since only a gateway refund can be reversed, but `Succeeded` is not terminal
 * in general. Backing values are stable wire/storage identifiers (they appear in
 * serialized refund event payloads) — renaming a case must never change them.
 */
enum RefundState: string
{
    case Requested = 'requested';
    case SubmittedToGateway = 'submitted_to_gateway';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Reversed = 'reversed';

    /**
     * A terminal state is final: {@see \JoelButcher\Billing\Core\Refunds\RefundLifecycle}
     * permits no transition out of it.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Failed, self::Reversed => true,
            self::Requested, self::SubmittedToGateway, self::Succeeded => false,
        };
    }
}
