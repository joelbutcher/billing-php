<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for Refunds. It only addresses a
 * stream by {@see RefundId} and persists newly recorded events — no find, query
 * or list methods. Reads belong to projections, never to this contract.
 *
 * @extends AggregateRootRepository<RefundAggregateRoot>
 */
interface RefundRepository extends AggregateRootRepository {}
