<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;

/**
 * Record, on the original order, that a credit note or a refund relieves part
 * of one of its lines: {@see $net} of the line's net and {@see $taxes} of its tax,
 * each a positive amount.
 *
 * Send it before you persist the credit note or the refund, so the original
 * order refuses a relief the line cannot bear before anything else is stored.
 */
final readonly class RecordLineCredit
{
    /**
     * @param list<TaxTotal> $taxes
     */
    public function __construct(
        public LineId $lineId,
        public Money $net,
        public array $taxes,
        public RelievingDocument $relievedBy,
    ) {}
}
