<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;

/**
 * Prices a drafted order into the {@see OrderTotals} the Ledger posts: the gross
 * amount due, and the tax inside it totalled per code.
 *
 * ## How an order-level discount interacts with tax
 *
 * **A discount reduces the net, and never the tax.** An order carrying 100.00 of
 * goods and 20.00 of tax, discounted by 10.00, is due 110.00 — of which 20.00 is
 * still owed to the tax authority and 90.00 is revenue.
 *
 * That is a deliberate choice, and it is not what a tax engine would do. Under
 * most real tax rules a discount reduces the taxable amount and the tax falls with
 * it, so the "correct" answer here is 91.67 net and 18.33 tax. Producing that
 * figure means apportioning one order-level discount back across lines that may
 * carry different rates, deciding the rounding direction on each apportioned
 * slice, and reconciling the remainder — arithmetic whose result appears on a
 * tax return and which the business, not this core, is answerable for. The core
 * has one standing rule about tax, stated on {@see \JoelButcher\Billing\Contracts\Ordering\TaxLine}:
 * amounts are frozen facts supplied by the business and are never recomputed or
 * derived from a rate. Silently re-apportioning them here would break exactly
 * that rule, in the place hardest to notice.
 *
 * So the discount falls entirely on the side the core *is* answerable for. A
 * business that wants the tax to move applies the discount at the line, restates
 * that line's `TaxLine`, and the reconciliation in {@see OrderLine} checks the
 * arithmetic it supplied. The order-level discount stays what it plainly is: a
 * reduction in what the business earns.
 *
 * A discount reduces what the order charges, so it can never exceed the net of
 * the order's charge lines. {@see self::assertDiscountsWithinCharges()} refuses a
 * larger one on every origin. Credit lines are not charges: they net to credit on
 * a corrective document, and because a discount can only reduce the charges, the
 * credit raised never exceeds what the credit lines return. Where credit lines
 * bring the net below the
 * tax, {@see self::assertTaxDoesNotExceedTheAmountDue()} refuses the order rather
 * than posting an entry nobody can defend.
 */
final class OrderPricing
{
    /**
     * Sum the lines, take off the order-level discounts, and total the tax per code.
     * An order with no lines cannot be priced and throws `InvalidArgumentException`.
     *
     * @param list<OrderLine>        $lines
     * @param list<DiscountSnapshot> $orderDiscounts
     */
    public static function amountDue(array $lines, array $orderDiscounts): OrderTotals
    {
        if ($lines === []) {
            throw new InvalidArgumentException('An order must have at least one line to be priced.');
        }

        $due = Money::zero($lines[0]->currency());

        foreach ($lines as $line) {
            $due = $due->plus($line->lineTotal);
        }

        foreach ($orderDiscounts as $discount) {
            $due = $due->minus($discount->appliedAmount);
        }

        return new OrderTotals($due, self::taxByCode($lines));
    }

    /**
     * Refuse discounts that add up to more than the order's charge lines allow. Each
     * line allows the lesser of its net of tax and its total, and a credit line
     * allows nothing, so a discount can only reduce new charges. The total caps a
     * line whose tax is negative: its net exceeds what it charges, and allowing the
     * whole net would let a discount take the order below zero. Capping or forfeiting a discount is
     * your decision, made before you apply it.
     *
     * @param non-empty-list<OrderLine> $lines
     * @param list<DiscountSnapshot>    $orderDiscounts
     *
     * @throws DomainException when the discounts exceed the charges' net
     */
    public static function assertDiscountsWithinCharges(array $lines, array $orderDiscounts): void
    {
        $zero = Money::zero($lines[0]->currency());
        $charges = $zero;

        foreach ($lines as $line) {
            $charges = $charges->plus(Money::max(Money::min($line->netOfTax(), $line->lineTotal), $zero));
        }

        $discounted = $zero;

        foreach ($orderDiscounts as $discount) {
            $discounted = $discounted->plus($discount->appliedAmount);
        }

        if ($discounted->isGreaterThan($charges)) {
            throw new DomainException(
                'A discount cannot exceed the charges it discounts; it is never customer credit.',
            );
        }
    }

    /**
     * A discount that eats past the net leaves the order owing more tax than it
     * is due in total, so the placement entry would have to credit a negative
     * revenue line. Refused as a domain fact rather than left to fail deep in the
     * Ledger, where the cause — the discount — is no longer visible.
     *
     * Tax exactly equal to the amount due is fine: a wholly inclusive-taxed order
     * earns no revenue and owes the lot onward. Only a negative net is incoherent.
     *
     * @throws DomainException when the tax owed exceeds the amount due
     */
    public static function assertTaxDoesNotExceedTheAmountDue(OrderTotals $totals): void
    {
        if ($totals->netOfTax()->isNegative()) {
            throw new DomainException(
                'An order discount cannot reduce the amount due below its tax; restate the tax lines instead.',
            );
        }
    }

    /**
     * Every line's tax components, summed by code, in the order the lines first
     * bore each code. Order matters only for determinism: it fixes the journal
     * line order of the placement entry, so re-pricing an unchanged order yields
     * a byte-identical posting.
     *
     * @param list<OrderLine> $lines
     *
     * @return list<TaxTotal>
     */
    private static function taxByCode(array $lines): array
    {
        /** @var array<string, Money> $byCode */
        $byCode = [];

        foreach ($lines as $line) {
            foreach ($line->taxLines as $tax) {
                $byCode[$tax->code] = ($byCode[$tax->code] ?? Money::zero($line->currency()))->plus($tax->amount);
            }
        }

        $totals = [];

        foreach ($byCode as $code => $amount) {
            /** @var non-empty-string $code */
            $code = (string) $code;
            $totals[] = new TaxTotal($code, $amount);
        }

        return $totals;
    }
}
