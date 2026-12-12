<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * The read port a saga uses to find the allocation streams behind a set of
 * orders, and how much each one is planning around.
 *
 * A saga must not query an aggregate repository: the domain repository contracts
 * are deliberately narrow (address a stream, persist events — no find, no query),
 * because reads belong to projections. This port is that projection seam.
 *
 * Implementations answer in the order they were asked, so a multi-order finance
 * advance funds the caller's priority order (see {@see \JoelButcher\Billing\Core\Process\FundingDistribution}).
 * Whatever the answer, the Allocation aggregate remains the authoritative cap
 * enforcer — a stale outstanding here produces a corrected allocation there, never
 * an over-allocation.
 */
interface ObligationTargetResolver
{
    /**
     * The obligations behind these orders, bounded by what each can still absorb.
     *
     * @return list<ObligationTarget>
     */
    public function outstanding(OrderId ...$orders): array;

    /**
     * The obligations a funding source actually funded, each bounded by what that
     * source allocated there — the ceiling a compensation may not exceed.
     *
     * @param non-empty-string $fundingSourceKey a {@see \JoelButcher\Billing\Contracts\Allocation\FundingSourceRef::key()}
     *
     * @return list<ObligationTarget>
     */
    public function allocatedBy(string $fundingSourceKey, OrderId ...$orders): array;
}
