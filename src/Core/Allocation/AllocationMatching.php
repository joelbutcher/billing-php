<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;
use DomainException;

/**
 * The two directions money moves through an allocation, and why they are treated
 * differently.
 *
 * {@see self::match()} caps. Funding offered to an obligation has already reached
 * the merchant, so refusing it would not send it back; it would leave real cash
 * recorded against nothing. Instead the match applies what the obligation can
 * absorb and returns the exact excess, which the aggregate records as an
 * overpayment fact for you to refund or credit to the customer's balance.
 *
 * {@see self::reverse()} refuses. A reversal is an instruction, not an arrival:
 * nothing has landed that must be accounted for, so reversing more than is
 * allocated is a mistake the caller can still correct.
 *
 * Both methods throw `DomainException` for a non-positive amount or a currency
 * mismatch.
 */
final class AllocationMatching
{
    /**
     * Match an offered amount against what an obligation still owes. Returns the
     * applied amount and the excess; never refuses an over-arrival.
     *
     * @param Money $offered   the slice of funding aimed at the obligation
     * @param Money $remaining the obligation's own still-unallocated amount (its cap), derived from recorded state
     */
    public static function match(Money $offered, Money $remaining): AllocationMatch
    {
        if (!$offered->isPositive()) {
            throw new DomainException('An allocated amount must be strictly positive.');
        }

        if ($offered->getCurrency()->getCurrencyCode() !== $remaining->getCurrency()->getCurrencyCode()) {
            throw new DomainException('The allocated amount currency must match the obligation currency.');
        }

        if ($offered->isGreaterThan($remaining)) {
            return new AllocationMatch($remaining, $offered->minus($remaining));
        }

        return new AllocationMatch($offered, Money::zero($offered->getCurrency()));
    }

    /**
     * Validate a reversal and return what stays allocated to the obligation
     * afterwards. Reversing more than is currently allocated throws.
     *
     * @param Money $amount             the amount being reversed
     * @param Money $currentlyAllocated the obligation's net allocated amount before this reversal
     */
    public static function reverse(Money $amount, Money $currentlyAllocated): Money
    {
        if (!$amount->isPositive()) {
            throw new DomainException('A reversed amount must be strictly positive.');
        }

        if ($amount->getCurrency()->getCurrencyCode() !== $currentlyAllocated->getCurrency()->getCurrencyCode()) {
            throw new DomainException('The reversed amount currency must match the allocated currency.');
        }

        if ($amount->isGreaterThan($currentlyAllocated)) {
            throw new DomainException('Cannot reverse more than the amount currently allocated to the obligation.');
        }

        return $currentlyAllocated->minus($amount);
    }
}
