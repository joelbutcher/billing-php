<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use Superscript\Monads\Option\Option;

/**
 * Which workflow an order belongs to: the `correlation_id` you placed it under. Answer it from
 * the lookup you already keep for routing the order's messages.
 *
 * A customer balance that settles shortfalls from credit records facts about an order inside
 * another unit of work, such as a top-up's credit.
 * {@see \JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator} asks
 * this port so those facts reach the order's settlement saga rather than the top-up's.
 */
interface OrderCorrelations
{
    /**
     * The order's `correlation_id`, or none when you do not know the order. With none, the
     * fact keeps the correlation it already carries, and a settlement that reaches a process
     * other than the order's is raised there as
     * {@see \JoelButcher\Billing\Core\Process\Notification\ShortfallSettlementUnclaimed}.
     *
     * **Never throw: answer none when you cannot answer.** It is asked while the balance's
     * write is being stored, alongside the credit that settled the claim. The decorator treats
     * a throw as none rather than lose that write, so a lookup that fails sends the
     * settlement astray just as an unknown order does.
     *
     * @return Option<CorrelationId>
     */
    public function correlationOf(OrderId $order): Option;
}
