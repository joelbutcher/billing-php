<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for lender statements. It only
 * addresses a stream by {@see LenderStatementId} and persists newly recorded
 * events, with no find, query or list methods. Reads belong to projections, never
 * to this contract.
 *
 * @extends AggregateRootRepository<LenderStatementAggregateRoot>
 */
interface LenderStatementRepository extends AggregateRootRepository {}
