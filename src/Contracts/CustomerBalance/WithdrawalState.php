<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

/**
 * Where a withdrawal of unused balance has got to.
 *
 * Requested → SubmittedToGateway → Paid | Failed, and a withdrawal the gateway
 * declines straight away goes Requested → Failed. {@see Paid} and {@see Failed}
 * are final. The backing values are stable identifiers; renaming a case must never
 * change them.
 */
enum WithdrawalState: string
{
    /** The money is reserved on the balance; the gateway has not been asked yet. */
    case Requested = 'requested';

    /** The gateway accepted the refund instruction; its outcome arrives later. */
    case SubmittedToGateway = 'submitted_to_gateway';

    /** The gateway confirmed the refund. The withdrawal now has a ledger fact. */
    case Paid = 'paid';

    /** The gateway declined. The reserved money is back on the balance. */
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Paid, self::Failed => true,
            self::Requested, self::SubmittedToGateway => false,
        };
    }
}
