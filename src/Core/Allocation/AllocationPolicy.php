<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Iter;

/**
 * The precondition for each funding command on an allocation, composing
 * {@see AllocationSplit}, {@see AllocationGuards} and {@see AllocationMatching}.
 *
 * An allocation opened with a line breakdown is funded line by line; one opened
 * without is funded at order level, and each mode refuses the other's command.
 * {@see self::assertLineSplitAllowed()} also returns what to record, so the
 * aggregate calls it once and records the result. Every method throws
 * `DomainException` on refusal, before anything is recorded.
 */
final class AllocationPolicy
{
    /**
     * @param array<string, Money> $lineCaps
     */
    public static function assertCanAllocateAtOrderLevel(array $lineCaps): void
    {
        if ($lineCaps !== []) {
            throw new DomainException('This order has a line breakdown; allocate across its lines.');
        }
    }

    /**
     * A waiver closes the order as a whole, so it has no line to land on and cannot be
     * split across lines.
     */
    public static function assertCanAllocateAcrossLines(FundingSourceRef $source): void
    {
        if ($source->kind === FundingSourceKind::Waiver) {
            throw new DomainException('A waiver closes the order as a whole; allocate it without lines.');
        }
    }

    /**
     * Whether a waiver offered now is one already recorded, so it records nothing again.
     *
     * A waiver reference is one fact for good. The same reference for the same amount is
     * the same decision delivered twice, and is a no-op. The same reference for any other
     * amount, or again once its allocation was reversed, is refused: the ledger counts the
     * reference once, so allocating it a second time would leave the two disagreeing.
     *
     * @param Money|null $recorded the amount this reference was first recorded for, null if never
     * @param Money      $net      what the reference has allocated to the order now, less than `$recorded`
     *                             once it has been reversed
     *
     * @return bool true when this is a redelivery to ignore, false when it is new
     */
    public static function isWaiverReplay(FundingSourceRef $source, ?Money $recorded, Money $net, Money $offered): bool
    {
        if ($recorded === null) {
            return false;
        }

        if (
            $recorded->getCurrency()->getCurrencyCode() === $offered->getCurrency()->getCurrencyCode()
            && $recorded->isEqualTo($offered)
            && $net->isEqualTo($recorded)
        ) {
            return true;
        }

        throw new DomainException(
            "waiver {$source->reference} was already recorded for {$recorded->getCurrency()} {$recorded->getAmount()}",
        );
    }

    /**
     * A waiver closes what the order still owes, so unlike money arriving it is never
     * capped and spilled: more than is owed would be an overpayment of nothing, and is
     * refused. A waiver in another currency is refused for the same reason, since it
     * could not be set against what is owed.
     *
     * @param Money $remaining what the order still owes: nothing, once it is closed
     * @param Money $amount    what the business is giving up
     */
    public static function assertWaivable(Money $remaining, Money $amount): void
    {
        $currency = $remaining->getCurrency();

        if ($amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
            throw new DomainException("A waiver must be in {$currency}, the currency the order owes.");
        }

        if (!$amount->isPositive()) {
            throw new DomainException('A waiver must be more than zero.');
        }

        if ($amount->isGreaterThan($remaining)) {
            throw new DomainException("only {$currency} {$remaining->getAmount()} is owed");
        }
    }

    /**
     * Validate a line-level split and match each slice against its line, returning
     * the per-line amounts to record and the total excess.
     *
     * The split reconciles to what the funding source is offering, not to the
     * order total. Reconciling to the total would let a line-itemised order be
     * funded only once, in full, by one source, ruling out split tender, deposit
     * then balance, and staged finance.
     *
     * The split's shape is checked whole: {@see AllocationSplit} refuses slices that
     * under- or over-sum `$offered`, target the same or a foreign line, or include
     * an order-level obligation, so no part of a malformed request is silently
     * dropped or invented. Once the shape is accepted, each slice is matched with
     * {@see AllocationMatching::match()} against what its own line still owes, and
     * each slice's excess is folded into one total. The offer is money that has
     * already arrived whichever line it is aimed at, so a slice that overruns its
     * line is capped, not refused.
     *
     * A closed allocation takes nothing more, so with `$closed` every line's remaining is
     * zero and the whole offer comes back as excess.
     *
     * It also re-checks that the line caps sum to the obligation total rather than
     * trusting that they were only ever produced by opening the allocation.
     *
     * @param Money                $offered        what this source is applying; the split must exhaust it
     * @param array<string, Money> $lineCaps       obligation key => the line's seeded cap
     * @param array<string, Money> $allocatedByKey obligation key => net already allocated to that line
     * @param bool                 $closed         whether the allocation has been closed
     */
    public static function assertLineSplitAllowed(
        OrderId $order,
        Money $obligationTotal,
        Money $offered,
        array $lineCaps,
        array $allocatedByKey,
        bool $closed,
        AllocatedAmount ...$slices,
    ): LineSplitMatch {
        if ($lineCaps === []) {
            throw new DomainException('This order has no line breakdown; allocate at order level.');
        }

        $capsTotal = Money::zero($obligationTotal->getCurrency());

        foreach ($lineCaps as $cap) {
            $capsTotal = $capsTotal->plus($cap);
        }

        if (!$capsTotal->isEqualTo($obligationTotal)) {
            throw new DomainException('The line caps must sum to the obligation total.');
        }

        // Checked before the split, so a foreign-currency offer is refused as a
        // domain rejection rather than surfacing as a Brick mismatch from the caps.
        if ($offered->getCurrency()->getCurrencyCode() !== $obligationTotal->getCurrency()->getCurrencyCode()) {
            throw new DomainException('The allocated amount currency must match the obligation currency.');
        }

        $validated = AllocationSplit::validate($offered, ...$slices);

        /** @var list<AllocatedAmount> $applied */
        $applied = [];
        $excess = Money::zero($obligationTotal->getCurrency());

        foreach ($validated as $slice) {
            AllocationGuards::assertBelongsToOrder($slice->obligation->order, $order);

            $key = $slice->obligation->key();

            if (!Iter\contains_key($lineCaps, $key)) {
                throw new DomainException('This split targets a line that is not part of this order\'s breakdown.');
            }

            $remaining = $closed
                ? Money::zero($obligationTotal->getCurrency())
                : $lineCaps[$key]->minus($allocatedByKey[$key] ?? Money::zero($obligationTotal->getCurrency()));
            $match = AllocationMatching::match($slice->amount, $remaining);

            if ($match->hasApplied()) {
                $applied[] = new AllocatedAmount($slice->obligation, $match->applied);
            }

            $excess = $excess->plus($match->excess);
        }

        return new LineSplitMatch($applied, $excess);
    }
}
