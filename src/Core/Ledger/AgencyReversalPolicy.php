<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\Math\BigInteger;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use Psl\Vec;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Decides how much of an agency placement one reversal gives back, given
 * the reversals already recorded against it.
 *
 * The reversal's tax is its own breakdown, code by code, relieved from the
 * account the placement booked each code to. Its amount net of tax
 * splits over what is left of the onward share, the fee and the commission, in
 * proportion, in whole minor units: each share is rounded down and the pennies
 * left over go one each to the first accounts that still have something left,
 * the onward share first. Splitting what is *left* rather than what was placed
 * means a run of partial reversals that ends at the placement returns every
 * account exactly to zero, however the pennies fell along the way.
 *
 * The placement aggregate calls this before recording a reversal; you rarely need
 * it on its own.
 */
final class AgencyReversalPolicy
{
    /**
     * @param list<AgencyReversalSplit> $earlier the reversals already recorded against the placement
     *
     * @return Result<AgencyReversalSplit, AgencyReversalRejection> `Err` when the net, or any code's tax,
     *     exceeds what the placement has left
     *
     * @throws InvalidArgumentException when the type reverses no supply, the currency differs, a code is negative,
     *     or a taxed placement is reversed with no breakdown at all (programmer error)
     */
    public static function decide(AgencyComponents $placed, array $earlier, Transaction $reversal): Result
    {
        self::assertReverses($reversal, $placed);

        $onward = $placed->owedOnward;
        $fee = $placed->fee;
        $commission = $placed->commission;

        foreach ($earlier as $split) {
            $onward = $onward->minus($split->owedOnward);
            $fee = $fee->minus($split->fee);
            $commission = $commission->minus($split->commission);
        }

        $net = $reversal->netOfTax();
        $remainingNet = $onward->plus($fee)->plus($commission);

        if ($net->isGreaterThan($remainingNet)) {
            return Err(AgencyReversalRejection::netExceedsRemaining($net, $remainingNet));
        }

        foreach ($reversal->taxes as $tax) {
            $remaining = $placed->taxFor($tax->code);

            foreach ($earlier as $split) {
                $remaining = $remaining->minus($split->taxFor($tax->code));
            }

            if ($tax->amount->isGreaterThan($remaining)) {
                return Err(AgencyReversalRejection::taxExceedsRemaining($tax->code, $tax->amount, $remaining));
            }
        }

        [$onwardShare, $feeShare, $commissionShare] = self::split($net, [$onward, $fee, $commission]);

        // Each code is relieved from the account the placement booked it to.
        $settlements = [];

        foreach ($reversal->taxes as $tax) {
            $settlements[$tax->code] = $placed->settlementOf($tax->code);
        }

        return Ok(
            new AgencyReversalSplit(
                $reversal->id,
                $placed->principal,
                $onwardShare,
                $feeShare,
                $commissionShare,
                $reversal->taxes,
                $settlements,
            ),
        );
    }

    /**
     * Checks that a transaction arriving under an id the placement has already
     * reversed is that same reversal again: the same amount net of tax and the same
     * tax under every code. Redelivery repeats a fact exactly, so a difference means
     * two facts share one id.
     *
     * @throws InvalidArgumentException when the transaction differs from the reversal recorded under its id
     *     (programmer error)
     */
    public static function assertRedelivery(AgencyReversalSplit $recorded, Transaction $reversal): void
    {
        $same = $recorded->netOfTax()->isEqualTo($reversal->netOfTax());

        foreach ($reversal->taxes as $tax) {
            $same = $same && $recorded->taxFor($tax->code)->isEqualTo($tax->amount);
        }

        foreach ($recorded->taxes as $tax) {
            $same = $same && $tax->amount->isEqualTo(self::taxOf($reversal, $tax->code));
        }

        if (!$same) {
            throw new InvalidArgumentException(
                "Transaction {$reversal->id->value} was already reversed with different amounts; one id names two facts.",
            );
        }
    }

    private static function taxOf(Transaction $reversal, string $code): Money
    {
        foreach ($reversal->taxes as $tax) {
            if ($tax->code === $code) {
                return $tax->amount;
            }
        }

        return Money::zero($reversal->money->getCurrency());
    }

    private static function assertReverses(Transaction $reversal, AgencyComponents $placed): void
    {
        if (!$reversal->type instanceof ReversesSupply) {
            throw new InvalidArgumentException(
                "A {$reversal->type->wireName()} transaction reverses no supply, so it cannot reverse a placement.",
            );
        }

        if (
            $reversal->money->getCurrency()->getCurrencyCode() !== $placed->owedOnward->getCurrency()->getCurrencyCode()
        ) {
            throw new InvalidArgumentException('A reversal must be in the currency of the placement it reverses.');
        }

        // Without a breakdown the whole amount would split over the onward share,
        // fee and commission, giving the principal back tax it was never owed.
        if ($reversal->taxes === [] && $placed->taxTotal()->isPositive()) {
            throw new InvalidArgumentException('A reversal of a taxed placement must carry its tax breakdown.');
        }

        foreach ($reversal->taxes as $tax) {
            if ($tax->amount->isNegative()) {
                throw new InvalidArgumentException(
                    "A reversal cannot owe tax code {$tax->code} back to a placement; {$tax->amount} is negative.",
                );
            }
        }
    }

    /**
     * Splits an amount over weights in proportion, in whole minor units. Each share
     * is rounded down, and the pennies left over go one each to the first weights
     * whose share is still below the weight. Rounding down loses less than a penny
     * on each weight it does not divide exactly, so fewer pennies are left than
     * there are such weights, and each of them has room for one.
     *
     * @param non-empty-list<Money> $weights none negative, summing to at least the amount
     *
     * @return non-empty-list<Money>
     */
    private static function split(Money $amount, array $weights): array
    {
        $currency = $amount->getCurrency();
        $minor = $amount->getMinorAmount()->toBigInteger();
        $minorWeights = Vec\map($weights, static fn(Money $weight): BigInteger => $weight
            ->getMinorAmount()
            ->toBigInteger());

        if ($minor->isZero()) {
            return Vec\map($weights, static fn(): Money => Money::zero($currency));
        }

        $total = BigInteger::sum(...$minorWeights);
        $shares = Vec\map($minorWeights, static fn(BigInteger $weight): BigInteger => $minor
            ->multipliedBy($weight)
            ->quotient($total));
        $left = $minor->minus(BigInteger::sum(...$shares));

        foreach ($minorWeights as $index => $weight) {
            if (!$left->isPositive() || !$shares[$index]->isLessThan($weight)) {
                continue;
            }

            $shares[$index] = $shares[$index]->plus(1);
            $left = $left->minus(1);
        }

        return Vec\map($shares, static fn(BigInteger $share): Money => Money::ofMinor($share, $currency));
    }
}
