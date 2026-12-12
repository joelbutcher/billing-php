<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for Allocations. It only addresses a
 * stream by {@see AllocationId} and persists newly recorded events — no find,
 * query or list methods. Reads belong to projections, never to this contract.
 *
 * @extends AggregateRootRepository<AllocationAggregateRoot>
 */
interface AllocationRepository extends AggregateRootRepository {}
