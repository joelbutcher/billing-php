<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * One order obligation a saga is about to move money against: which
 * {@see AllocationId} stream owns it, which {@see OrderId} it belongs to, and the
 * money bound the saga plans around.
 *
 * That bound means the obligation's outstanding amount when planning a
 * distribution, and the amount already allocated by the source being undone
 * when planning a compensation. It is a planning hint only: the Allocation
 * aggregate derives its own cap from its own stream and never trusts a
 * caller-supplied outstanding, so a plan that overshoots is corrected there
 * rather than here. Zero is meaningful (a settled obligation, or a source that
 * never funded this order) — negative is not.
 *
 * A read-side shape: sagas obtain these through {@see ObligationTargetResolver},
 * because reads belong to projections and never to a repository contract.
 */
final readonly class ObligationTarget
{
    public function __construct(
        public AllocationId $allocation,
        public OrderId $order,
        public Money $amount,
    ) {
        if ($amount->isNegative()) {
            throw new InvalidArgumentException('An obligation target amount cannot be negative.');
        }
    }
}
