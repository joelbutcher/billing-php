<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * One tax code's total across a whole order — every {@see TaxLine} bearing
 * {@see $code}, summed. It is the order-level counterpart of a line's tax
 * component, and the unit the Ledger posts: one credit to
 * `tax_liability:{code}` per code at placement, and one debit per code when a
 * ledger transaction that reverses the supply carries it back
 * ({@see \JoelButcher\Billing\Contracts\Ledger\Transaction::$taxes}).
 *
 * {@see TaxLine::$treatment} is deliberately absent. Inclusive and exclusive
 * only differ in how a *line total* was arrived at; by the time the tax is
 * totalled the arithmetic is done and both owe the same authority the same
 * money. {@see TaxLine::$label} is absent for the same reason it is not the
 * dimension on the liability account: it is display text, and two lines
 * carrying the same code with differently-worded labels are one liability.
 */
final readonly class TaxTotal
{
    /** @var non-empty-string */
    public string $code;

    public function __construct(
        string $code,
        public Money $amount,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('A tax total code cannot be empty.');
        }

        $this->code = $code;
    }
}
