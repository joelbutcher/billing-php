<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;

/**
 * Credit a line an earlier order charged, on a still-drafted corrective document.
 *
 * {@see $taxes} is the tax credited with {@see $net}, one entry per code, worked
 * out by you as for any other line. Read {@see $position} from the original
 * order's `creditPosition()`, and record the same relief there with
 * {@see RecordLineCredit} before you persist the credit note.
 */
final readonly class CreditOrderLine
{
    /**
     * @param list<TaxTotal> $taxes
     * @param non-empty-string $description
     */
    public function __construct(
        public LineId $lineId,
        public CreditableLine $position,
        public Money $net,
        public array $taxes,
        public string $description,
    ) {}
}
