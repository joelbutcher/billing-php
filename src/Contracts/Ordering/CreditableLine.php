<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use InvalidArgumentException;
use Psl\Iter;

/**
 * The credit capacity of one original order line: what it was charged net of
 * tax, how much of that has already been credited, and the same position for
 * each tax bucket it bore. Build it from your records of the original line; the
 * core uses it to bound a credit line and the tax you credit with it.
 *
 * A credit can never take a line below zero: you cannot credit more than the
 * original line was charged, so the cumulative credit against a line is capped
 * by construction rather than checked at placement. That is a bound on each
 * line, not on the document's net ({@see OrderOrigin::isCorrective()} decides
 * which documents may carry credit lines at all).
 *
 * The credit's tax is a fact you supply, as on every other line, worked out by
 * the rules that applied to the original supply. The position bounds it: no code
 * the line never bore, no more than a bucket has left, and a credit that clears
 * the line's net must clear every bucket with it, so a line never closes with tax
 * still on it. {@see taxFor()} works out a share at the line's original rate if you
 * want a starting figure; the core never calls it.
 *
 * {@see $credits} names the original line and the tax point it was supplied on, so a
 * downstream tax-period projection can attribute the adjustment without walking
 * back through the original document.
 *
 * Read it from the original order with {@see OrderAggregateRoot::creditPosition()},
 * which counts every credit note and refund already recorded against the line.
 * A document still checks only the position it is handed, so record its relief on
 * the original order with {@see OrderAggregateRoot::recordLineCredit()} as well:
 * the original refuses a relief the line cannot bear, whatever position the
 * document was built from.
 */
final readonly class CreditableLine
{
    /** @var list<CreditableTax> */
    public array $taxes;

    /**
     * @param list<CreditableTax> $taxes one bucket per distinct tax code on the original line
     */
    public function __construct(
        public CreditedLine $credits,
        public Money $chargedNet,
        public Money $creditedNet,
        array $taxes,
    ) {
        $currency = $chargedNet->getCurrency();

        if ($creditedNet->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
            throw new InvalidArgumentException('A creditable line\'s charged and credited nets must share a currency.');
        }

        if ($chargedNet->isNegative()) {
            throw new InvalidArgumentException('A creditable line cannot have been charged a negative net.');
        }

        if ($creditedNet->isNegative()) {
            throw new InvalidArgumentException('A creditable line cannot have a negative already-credited net.');
        }

        if ($creditedNet->isGreaterThan($chargedNet)) {
            throw new InvalidArgumentException('A creditable line is already credited beyond what it was charged.');
        }

        $seen = [];

        foreach ($taxes as $tax) {
            if ($tax->charged->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('A creditable tax bucket must share the line currency.');
            }

            if (Iter\contains($seen, $tax->code)) {
                throw new InvalidArgumentException("Tax code {$tax->code} appears twice on one creditable line.");
            }

            $seen[] = $tax->code;
        }

        $this->taxes = $taxes;
    }

    /** The net still available to credit: charged less already credited. */
    public function remainingNet(): Money
    {
        return $this->chargedNet->minus($this->creditedNet);
    }

    /**
     * Whether a further credit of {@see $net} is allowed: same currency, strictly
     * positive, and no greater than {@see remainingNet()}.
     *
     * Strictly positive because a credit of nothing is not a credit, and a
     * negative one is a charge wearing a credit's clothes — it belongs on its own
     * document where it can be priced, taxed and agreed as the new commitment it
     * is, rather than smuggled in as a reduction of an old one.
     */
    public function permits(Money $net): bool
    {
        if ($net->getCurrency()->getCurrencyCode() !== $this->chargedNet->getCurrency()->getCurrencyCode()) {
            return false;
        }

        if (!$net->isPositive()) {
            return false;
        }

        return $net->isLessThanOrEqualTo($this->remainingNet());
    }

    /**
     * A suggestion for the tax to credit alongside {@see $net}: one entry per
     * bucket, at the rate originally charged. The core never calls it; your credit
     * records whatever tax you supply. A credit that clears the line returns each
     * bucket's exact remainder, so the buckets close to zero.
     *
     * Each proportional share is also capped at its bucket's remainder, not only on
     * the credit that clears the net. HALF_UP rounding of a repeating fraction can
     * overshoot on an earlier step (three equal thirds of a 100.00/20.00 line each
     * round to 6.67), and without the cap a bucket could fill before the credit meant
     * to close it.
     *
     * Call {@see permits()} first: an over-large net is not reduced here.
     *
     * @return list<TaxTotal>
     */
    public function taxFor(Money $net): array
    {
        $exhausts = $net->isEqualTo($this->remainingNet());

        $credited = [];

        foreach ($this->taxes as $tax) {
            $amount = $exhausts ? $tax->remaining() : $this->proportionOf($tax, $net);

            $credited[] = new TaxTotal($tax->code, Money::min($amount, $tax->remaining()));
        }

        return $credited;
    }

    /**
     * This bucket's share of a partial credit: charged tax times the fraction of
     * the charged net being credited. A line charged nothing net bore no rate to
     * recover, so there is nothing to apportion.
     *
     * Computed exactly and rounded once, at the end. Rounding the fraction first
     * rounds twice, and the first rounding decides the second whenever the true
     * share sits on a half-penny: 5% tax on a 3.00 line is 0.15, and crediting 0.10
     * of it is exactly 0.005 of tax, which HALF_UP files as 0.01, but 0.10 / 3.00
     * cut to 12 decimal places puts the share a hair under the half and files 0.00.
     * The last credit would still close the bucket, but each credit note in between
     * would file the wrong tax.
     */
    private function proportionOf(CreditableTax $tax, Money $net): Money
    {
        if (!$this->chargedNet->isPositive()) {
            return Money::zero($this->chargedNet->getCurrency());
        }

        $exact = $tax
            ->charged
            ->toRational()
            ->multipliedBy($net->getAmount())
            ->dividedBy($this->chargedNet->getAmount());

        return Money::of(
            $exact->getAmount(),
            $tax->charged->getCurrency(),
            $tax->charged->getContext(),
            RoundingMode::HalfUp,
        );
    }
}
