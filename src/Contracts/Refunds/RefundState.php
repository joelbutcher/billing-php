<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

/**
 * The lifecycle state of a Refund — the outbound sibling of a Payment.
 *
 * Requested → SubmittedToGateway → Succeeded | Failed. {@see Succeeded} and
 * {@see Failed} are terminal: a refund records no further state once it reaches
 * either. Backing values are stable wire/storage identifiers (they appear in
 * serialized refund event payloads) — renaming a case must never change them.
 */
enum RefundState: string
{
    case Requested = 'requested';
    case SubmittedToGateway = 'submitted_to_gateway';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * A terminal state is final: {@see \JoelButcher\Billing\Core\Refunds\RefundLifecycle}
     * permits no transition out of it.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed => true,
            self::Requested, self::SubmittedToGateway => false,
        };
    }
}
