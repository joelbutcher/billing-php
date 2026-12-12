<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for principal terms. It only
 * addresses a stream by {@see PrincipalTermsId} and persists newly recorded
 * events — no find, query or list methods. Reads belong to projections, never to
 * this contract.
 *
 * @extends AggregateRootRepository<PrincipalTermsAggregateRoot>
 */
interface PrincipalTermsRepository extends AggregateRootRepository {}
