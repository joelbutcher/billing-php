<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A single tax component snapshotted onto an {@see OrderLine} (e.g. a sales tax, a levy).
 * The amount is a frozen money fact supplied by the business at draft time; the
 * core never recomputes it and never derives it from a rate.
 *
 * {@see $code} is the machine identifier the Ledger dimensions its tax liability
 * account by (`tax_liability:VAT_STD`), and is a permanent wire identifier.
 * {@see $label} is human display text and carries no behaviour — the two are
 * separate for the same reason {@see \JoelButcher\Billing\Contracts\Shared\Provider}
 * is not a display name: a report grouping by a label would regroup itself the
 * day someone rewrites "TAX" as "TAX @ 20%".
 *
 * {@see $treatment} is what makes an order line's total checkable — see
 * {@see TaxTreatment} for why an amount alone cannot be.
 */
final readonly class TaxLine
{
    public function __construct(
        public string $code,
        public string $label,
        public TaxTreatment $treatment,
        public Money $amount,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('A tax line code cannot be empty.');
        }

        if ($label === '') {
            throw new InvalidArgumentException('A tax line label cannot be empty.');
        }
    }

    /**
     * Whether this component is added to the line's subtotal to reach its total.
     * Inclusive tax is already inside the subtotal and adds nothing.
     */
    public function addsToLineTotal(): bool
    {
        return $this->treatment === TaxTreatment::Exclusive;
    }

    public function equals(self $other): bool
    {
        return (
            $other->code === $this->code
            && $other->label === $this->label
            && $other->treatment === $this->treatment
            && $other->amount->getCurrency()->getCurrencyCode() === $this->amount->getCurrency()->getCurrencyCode()
            && $other->amount->isEqualTo($this->amount)
        );
    }
}
