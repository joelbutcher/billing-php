<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * The domain repository for the Ledger aggregate. Intentionally thin: it adds no
 * `find`, query, list or reporting methods — an aggregate repository addresses a
 * stream by id and persists newly recorded events; reads belong to projections.
 *
 * @extends AggregateRootRepository<LedgerAggregateRoot>
 */
interface LedgerRepository extends AggregateRootRepository {}
