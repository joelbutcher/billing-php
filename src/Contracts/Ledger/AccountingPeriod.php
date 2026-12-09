<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use InvalidArgumentException;

/**
 * A reporting period the books are closed for — a month, a quarter, a 13-period
 * retail year; the ledger does not care which, only when it ends.
 *
 * The period is identified by the instant it **closes at**, which is exclusive:
 * an entry stamped exactly at that instant belongs to the period starting there,
 * not the one ending there. Half-open is the only convention under which an
 * entry's period does not depend on which end you ask from.
 *
 * Only the end matters because closes are sequential — you close January, then
 * February — so "closed through T" is the complete state, and carrying a start
 * as well would let two periods disagree about the gap between them.
 * {@see $label} is what a report calls it, and carries no behaviour.
 */
final readonly class AccountingPeriod
{
    /** @var non-empty-string */
    public string $label;

    public function __construct(
        string $label,
        public Instant $closesAt,
    ) {
        if ($label === '') {
            throw new InvalidArgumentException('An accounting period label cannot be empty.');
        }

        $this->label = $label;
    }

    /**
     * Whether `$at` is strictly before this period's close. The period has no
     * start, so this says nothing
     * about how long ago `$at` was: a date from years before the period began is
     * just as "open to" it as one from yesterday.
     */
    public function isOpenTo(Instant $at): bool
    {
        return $at->isBefore($this->closesAt);
    }
}
