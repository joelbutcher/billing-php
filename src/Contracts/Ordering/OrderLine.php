<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Currency;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Psl\Iter;
use Superscript\Monads\Option\Option;

/**
 * One priced line on an order, snapshotted at draft time: quantity, unit amount,
 * line discounts, tax components and the line total. Every amount is a money
 * fact your business supplies; the core checks that they agree but never
 * reprices them.
 *
 * The constructor refuses a line whose {@see $lineTotal} is not quantity times
 * unit amount, less discounts, plus exclusive tax, and a line whose tax would
 * exceed its total. Negative amounts are allowed here ({@see self::isSigned()});
 * whether a document may carry them depends on its {@see OrderOrigin}.
 */
final readonly class OrderLine
{
    /**
     * @param Option<ExternalRef>   $externalProductRef
     * @param list<DiscountSnapshot> $lineDiscounts
     * @param list<TaxLine>          $taxLines
     */
    public function __construct(
        public LineId $lineId,
        public Option $externalProductRef,
        public string $description,
        public int $quantity,
        public Money $unitAmount,
        public array $lineDiscounts,
        public array $taxLines,
        public Money $lineTotal,
    ) {
        if ($description === '') {
            throw new InvalidArgumentException('An order line description cannot be empty.');
        }

        if ($quantity < 1) {
            throw new InvalidArgumentException('An order line quantity must be at least one.');
        }

        $currency = $unitAmount->getCurrency();

        if ($lineTotal->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
            throw new InvalidArgumentException('An order line total must share the unit amount currency.');
        }

        foreach ($lineDiscounts as $discount) {
            if ($discount->appliedAmount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('An order line discount must share the line currency.');
            }
        }

        foreach ($taxLines as $tax) {
            if ($tax->amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('An order line tax must share the line currency.');
            }
        }

        // The line total is the business's frozen figure, but it must agree with
        // the components it is a total *of*. Without this, `2 x 100.00` with a
        // stated total of `5.00` prices at 5.00 and every downstream fact — the
        // amount due, the allocation cap, the journal entry — inherits it.
        if (!$lineTotal->isEqualTo($this->reconciledTotal())) {
            throw new InvalidArgumentException('An order line total must equal its quantity times unit amount, less its discounts, '
            . 'plus its exclusive tax.');
        }

        // Inclusive tax is carved out of the total, so it cannot be larger than
        // the total it sits inside. Checked in whichever direction the line runs:
        // a credit line's net is negative, and its tax may not overshoot past it.
        $net = $this->netOfTax();

        if ($lineTotal->isNegative() ? $net->isPositive() : $net->isNegative()) {
            throw new InvalidArgumentException('An order line\'s tax cannot exceed its total.');
        }
    }

    /**
     * The line before any exclusive tax: quantity times unit amount, less every
     * line discount. Inclusive tax is already inside this figure.
     */
    public function subtotal(): Money
    {
        $subtotal = $this->unitAmount->multipliedBy($this->quantity);

        foreach ($this->lineDiscounts as $discount) {
            $subtotal = $subtotal->minus($discount->appliedAmount);
        }

        return $subtotal;
    }

    /** Every tax component on the line, inclusive and exclusive alike. */
    public function taxTotal(): Money
    {
        $total = Money::zero($this->currency());

        foreach ($this->taxLines as $tax) {
            $total = $total->plus($tax->amount);
        }

        return $total;
    }

    /**
     * What the line contributes to revenue: its total less all of its tax. This
     * is the figure the Ledger credits to income; {@see taxTotal()} is the figure
     * it credits to the tax authority.
     */
    public function netOfTax(): Money
    {
        return $this->lineTotal->minus($this->taxTotal());
    }

    /** The total the components add up to, against which {@see $lineTotal} is checked. */
    private function reconciledTotal(): Money
    {
        $total = $this->subtotal();

        foreach ($this->taxLines as $tax) {
            if (!$tax->addsToLineTotal()) {
                continue;
            }

            $total = $total->plus($tax->amount);
        }

        return $total;
    }

    public function currency(): Currency
    {
        return $this->unitAmount->getCurrency();
    }

    /**
     * Whether the line carries a negative amount. Only a corrective document may
     * hold one ({@see OrderOrigin::isCorrective()}).
     */
    public function isSigned(): bool
    {
        return $this->unitAmount->isNegative() || $this->lineTotal->isNegative();
    }

    /**
     * Equality by components. {@see $lineTotal} is deliberately absent: the
     * constructor reconciles it against quantity, unit amount, discounts and
     * exclusive tax, so two lines agreeing on all of those necessarily agree on
     * the total, and comparing it as well would add nothing.
     */
    public function equals(self $other): bool
    {
        if (
            !$this->lineId->equals($other->lineId)
            || $this->description !== $other->description
            || $this->quantity !== $other->quantity
            || !$this->productReferenceEquals($other->externalProductRef)
            || $this->unitAmount->getCurrency()->getCurrencyCode() !== $other->unitAmount->getCurrency()->getCurrencyCode()
            || !$this->unitAmount->isEqualTo($other->unitAmount)
        ) {
            return false;
        }

        return $this->discountsEqual($other->lineDiscounts) && $this->taxLinesEqual($other->taxLines);
    }

    /**
     * @param Option<ExternalRef> $other
     */
    private function productReferenceEquals(Option $other): bool
    {
        if ($this->externalProductRef->isSome() !== $other->isSome()) {
            return false;
        }

        if ($this->externalProductRef->isNone()) {
            return true;
        }

        return $this->externalProductRef
            ->expect('both references are Some at this point')
            ->equals($other->expect('both references are Some at this point'));
    }

    /**
     * @param list<DiscountSnapshot> $other
     */
    private function discountsEqual(array $other): bool
    {
        if (Iter\count($this->lineDiscounts) !== Iter\count($other)) {
            return false;
        }

        foreach ($this->lineDiscounts as $index => $discount) {
            if (!$discount->equals($other[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<TaxLine> $other
     */
    private function taxLinesEqual(array $other): bool
    {
        if (Iter\count($this->taxLines) !== Iter\count($other)) {
            return false;
        }

        foreach ($this->taxLines as $index => $tax) {
            if (!$tax->equals($other[$index])) {
                return false;
            }
        }

        return true;
    }
}
