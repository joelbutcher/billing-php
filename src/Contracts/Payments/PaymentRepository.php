<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * Thin, domain-narrowed aggregate repository for Payments. It only addresses a
 * stream by {@see PaymentId} and persists newly recorded events — no find, query
 * or list methods. Reads belong to projections, never to this contract.
 *
 * @extends AggregateRootRepository<PaymentAggregateRoot>
 */
interface PaymentRepository extends AggregateRootRepository {}
