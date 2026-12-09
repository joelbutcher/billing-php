<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Close an order's open claim because you gave up the receivable it was settling. Apply with
 * `writeOffShortfall()`, and post the loss in the ledger as a `write_off` against the order.
 */
final readonly class WriteOffShortfall
{
    /**
     * @param non-empty-string $reference the write-off the receivable is given up under
     */
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public OrderId $orderId,
        public string $reference,
    ) {}
}
