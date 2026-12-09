<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * The internal credit one order may draw on: the runner's answer to a
 * {@see FactKind::AvailableBalance} question, naming the balance stream the credit lives on.
 *
 * `$settlesShortfalls` says whether that balance settles shortfalls from credit
 * ({@see \JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot::settlesShortfallsFromCredit()}).
 * When it does and the credit cannot cover the order, the saga records the rest as a claim
 * on the balance, which later credit pays. Leave it false, the default, and an order the
 * balance cannot cover is left for the customer to pay some other way.
 */
final readonly class AvailableBalance
{
    public function __construct(
        public OrderId $order,
        public CustomerBalanceId $balance,
        public Money $available,
        public bool $settlesShortfalls = false,
    ) {
        if ($available->isNegative()) {
            throw new InvalidArgumentException('An available balance cannot be negative.');
        }
    }
}
