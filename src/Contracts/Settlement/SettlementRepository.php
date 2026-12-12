<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for Settlements. It only addresses a
 * stream by {@see SettlementId} and persists newly recorded events — no find,
 * query or list methods. Reads (which charges are already accounted for, open
 * discrepancies, …) belong to projections, never to this contract.
 *
 * @extends AggregateRootRepository<SettlementAggregateRoot>
 */
interface SettlementRepository extends AggregateRootRepository {}
