<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * One tax bucket's credit capacity on an original order line: what was charged
 * under a tax {@see $code}, and how much of it has already been credited back.
 *
 * Buckets are tracked separately and never share capacity. A standard rate, a reduced rate,
 * a levy and an exempt amount can all sit on one line, and each is owed to
 * a different place under a different rule — crediting one out of another's
 * remainder would file the wrong tax in the wrong bucket while the line's total
 * still looked right.
 */
final readonly class CreditableTax
{
    public function __construct(
        public string $code,
        public Money $charged,
        public Money $credited,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('A creditable tax code cannot be empty.');
        }

        if ($credited->getCurrency()->getCurrencyCode() !== $charged->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('A tax bucket\'s charged and credited amounts must share a currency.');
        }

        if ($charged->isNegative()) {
            throw new InvalidArgumentException('A tax bucket cannot have been charged a negative amount.');
        }

        if ($credited->isNegative()) {
            throw new InvalidArgumentException("Tax bucket {$code} cannot have a negative already-credited amount.");
        }

        if ($credited->isGreaterThan($charged)) {
            throw new InvalidArgumentException("Tax bucket {$code} is already credited beyond what it was charged.");
        }
    }

    /** What is left to credit in this bucket. */
    public function remaining(): Money
    {
        return $this->charged->minus($this->credited);
    }
}
