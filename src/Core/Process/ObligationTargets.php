<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use Psl\Iter;

/**
 * The guards every funding plan shares, in both directions: there must be
 * somewhere for the money to go, the amount must actually move money, one plan
 * never spans currencies, and no obligation may appear twice — a repeated
 * obligation would silently double-count against a single Allocation stream.
 *
 * Kept in one place so {@see FundingDistribution} and {@see FundingCompensation}
 * cannot drift apart.
 */
final class ObligationTargets
{
    /**
     * @throws DomainException when there are no targets, the funding is not positive, a target's
     *                         currency differs from the funding's, or an obligation appears twice
     */
    public static function assertPlannable(FundingPlanKind $kind, Money $funding, ObligationTarget ...$targets): void
    {
        if ($targets === []) {
            throw new DomainException("A funding {$kind->value} must name at least one obligation target.");
        }

        if (!$funding->isPositive()) {
            throw new DomainException("A {$kind->participle()} funding amount must be strictly positive.");
        }

        /** @var list<non-empty-string> $seen */
        $seen = [];

        foreach ($targets as $target) {
            if ($target->amount->getCurrency()->getCurrencyCode() !== $funding->getCurrency()->getCurrencyCode()) {
                throw new DomainException(
                    "An obligation target currency must match the {$kind->participle()} funding currency.",
                );
            }

            if (Iter\contains($seen, $target->order->value)) {
                throw new DomainException("A funding {$kind->value} cannot target the same obligation twice.");
            }

            $seen[] = $target->order->value;
        }
    }

    /**
     * The total money bound across every target — the ceiling a compensation may
     * not exceed.
     */
    public static function total(Currency $currency, ObligationTarget ...$targets): Money
    {
        $total = Money::zero($currency);

        foreach ($targets as $target) {
            $total = $total->plus($target->amount);
        }

        return $total;
    }
}
