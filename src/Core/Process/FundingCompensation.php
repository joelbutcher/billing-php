<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;

/**
 * Plans how money taken back from one funding source is unwound across the obligations it
 * funded: each target gives back at most what this source allocated there, in the order given,
 * until the amount is accounted for.
 *
 * Unlike a distribution, a compensation refuses to exceed what the source allocated. Reversing
 * more would take money out of an obligation that this source never put there.
 */
final class FundingCompensation
{
    /**
     * @param Money $funding the amount being taken back (a clawback, a chargeback)
     * @param ObligationTarget ...$targets the obligations this source funded, each bounded by what
     *                                     it allocated there, in unwinding order
     *
     * @return list<ReverseAllocation>
     *
     * @throws DomainException when the targets cannot be planned (see {@see ObligationTargets}) or
     *                         the amount exceeds what the source allocated across them
     */
    public static function plan(FundingSourceRef $source, Money $funding, ObligationTarget ...$targets): array
    {
        ObligationTargets::assertPlannable(FundingPlanKind::Compensation, $funding, ...$targets);

        $allocated = ObligationTargets::total($funding->getCurrency(), ...$targets);

        if ($funding->isGreaterThan($allocated)) {
            throw new DomainException(
                "A funding compensation cannot exceed the {$allocated} the funding source allocated.",
            );
        }

        /** @var list<ReverseAllocation> $commands */
        $commands = [];
        $outstanding = $funding;

        foreach ($targets as $target) {
            $reversed = Money::min($outstanding, $target->amount);

            // Also what ends the plan once the whole amount is accounted for: `$outstanding` never
            // grows and never goes below zero, so every target after that point reverses nothing.
            if (!$reversed->isPositive()) {
                continue;
            }

            $commands[] = new ReverseAllocation(
                $target->allocation,
                $source,
                ObligationRef::forOrder($target->order),
                $reversed,
            );
            $outstanding = $outstanding->minus($reversed);
        }

        return $commands;
    }
}
