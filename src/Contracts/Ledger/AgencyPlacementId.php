<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies the stream that tracks one agency placement and every
 * reversal against it. There is one placement per order, so build it from the
 * order with {@see self::forOrder()}.
 *
 * The value is the order's id behind a fixed `agency_placement:` prefix, so
 * the placement's stream never shares an aggregate-root id with its order's in an
 * event store that holds every stream in one table. The prefix is written into
 * stored messages and never changes.
 */
final readonly class AgencyPlacementId extends AggregateRootIdentifier
{
    private const string PREFIX = 'agency_placement:';

    public static function forOrder(OrderId $order): self
    {
        return self::fromString(self::PREFIX . $order->value);
    }
}
