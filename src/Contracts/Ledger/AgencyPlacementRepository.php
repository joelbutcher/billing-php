<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for agency placements. It only
 * addresses a stream by {@see AgencyPlacementId} and persists newly recorded
 * events — no find, query or list methods. Reads belong to projections, never to
 * this contract.
 *
 * Back it with a message repository that refuses a stale version. That refusal is
 * what makes two concurrent reversals of one placement take turns: the second
 * persist fails, and a retry reads the first reversal before deciding.
 *
 * @extends AggregateRootRepository<AgencyPlacementAggregateRoot>
 */
interface AgencyPlacementRepository extends AggregateRootRepository {}
