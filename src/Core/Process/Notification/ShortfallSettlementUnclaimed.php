<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * A balance paid `$amount` towards an order's claim (a `billing.balance.applied_to_order` with
 * `settles_shortfall`), and it reached an order-settlement process that holds no claim on
 * that balance for the order. The money has left the balance, and nothing will allocate it.
 *
 * Almost always this is a missing correlation: the settlement was recorded inside a credit
 * and stamped with the credit's `correlation_id`, not the order's, so it reached a fresh
 * process instead of the order's own. Stamp settlements with
 * {@see \JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator}. Raised
 * once per settlement fact; route it to someone who can allocate the money by hand.
 */
final readonly class ShortfallSettlementUnclaimed
{
    public function __construct(
        public OrderId $order,
        public CustomerBalanceId $balance,
        public Money $amount,
        public Instant $raisedAt,
    ) {}
}
