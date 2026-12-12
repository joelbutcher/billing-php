<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use Psl\Iter;

/**
 * Plans how money brought in by one funding source is offered across the obligations it funds.
 *
 * Each target in turn is offered up to what it still owes; the last target is offered whatever
 * remains. Over-offering is safe because Allocation caps what it applies and records the excess
 * as an overpayment, whereas truncating here would silently drop money that has already arrived.
 *
 * Each offer carries the source's capacity as the plan stands: the whole funding, less what
 * earlier targets were offered.
 */
final class FundingDistribution
{
    /**
     * @param Money $funding the whole amount the source brought in
     * @param ObligationTarget ...$targets the obligations to fund, in priority order
     *
     * @return list<AllocateFunding>
     *
     * @throws \DomainException when the targets cannot be planned (see {@see ObligationTargets})
     */
    public static function plan(FundingSourceRef $source, Money $funding, ObligationTarget ...$targets): array
    {
        ObligationTargets::assertPlannable(FundingPlanKind::Distribution, $funding, ...$targets);

        /** @var list<AllocateFunding> $commands */
        $commands = [];
        $unassigned = $funding;
        $last = Iter\count($targets) - 1;

        foreach ($targets as $index => $target) {
            $offered = $index === $last ? $unassigned : Money::min($unassigned, $target->amount);

            // Also what ends the plan once the funding is used up: `$unassigned` never grows and
            // never goes below zero, so every target after that point is offered nothing.
            if (!$offered->isPositive()) {
                continue;
            }

            $commands[] = new AllocateFunding(
                $target->allocation,
                $source,
                $offered,
                new FundingCapacity($funding, $funding->minus($unassigned)),
            );
            $unassigned = $unassigned->minus($offered);
        }

        return $commands;
    }
}
