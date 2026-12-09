<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

/**
 * The reconciliation state of one report line: matched to a known Transaction,
 * or unmatched (and therefore carried by an unmatched-line discrepancy — a line
 * is never silently dropped). Backing values are stable wire identifiers.
 */
enum SettlementLineStatus: string
{
    case Matched = 'matched';
    case Unmatched = 'unmatched';
}
