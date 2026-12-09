<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Loads and persists lender advances by {@see LenderAdvanceId}, and nothing else.
 * There are no find, query or list methods: build a projection for reads.
 *
 * @extends AggregateRootRepository<LenderAdvanceAggregateRoot>
 */
interface LenderAdvanceRepository extends AggregateRootRepository {}
