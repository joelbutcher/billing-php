<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for customer balances. It only
 * addresses a stream by {@see CustomerBalanceId} and persists newly recorded
 * events — no find, query or list methods. Reads belong to projections, never to
 * this contract.
 *
 * @extends AggregateRootRepository<CustomerBalanceAggregateRoot>
 */
interface CustomerBalanceRepository extends AggregateRootRepository {}
