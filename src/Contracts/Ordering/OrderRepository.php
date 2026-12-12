<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for Orders. It only addresses a
 * stream by {@see OrderId} and persists newly recorded events — no find, query
 * or list methods. Reads belong to projections, never to this contract.
 *
 * @extends AggregateRootRepository<OrderAggregateRoot>
 */
interface OrderRepository extends AggregateRootRepository {}
