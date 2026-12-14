<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * One line of a lender statement: the lender resource it settles (an advance, a
 * clawback, a commission, referenced by {@see ExternalRef} only) and the amount.
 *
 * The amount is signed from the business's side of the table: positive when the
 * lender pays the business, negative when the business owes the lender. A
 * statement mixes both, and a bare magnitude could not tell an advance from the
 * clawback that unwinds it. A line that moves nothing is refused, since it would
 * only hide a line the lender should not have listed.
 */
final readonly class LenderStatementLine
{
    public function __construct(
        public ExternalRef $reference,
        public Money $amount,
    ) {
        if ($amount->isZero()) {
            throw new InvalidArgumentException('A lender statement line cannot be zero.');
        }
    }

    public function equals(self $other): bool
    {
        return $other->reference->equals($this->reference) && $other->amount->isEqualTo($this->amount);
    }
}
