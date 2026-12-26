<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

/**
 * A discount frozen onto an order or a line at draft time. {@see $appliedAmount}
 * is the money already worked out; {@see $kind} only records how it was derived,
 * and the core never recomputes it.
 */
final readonly class DiscountSnapshot
{
    /**
     * @param Option<ExternalRef> $externalDiscountRef
     */
    public function __construct(
        public Option $externalDiscountRef,
        public string $label,
        public DiscountKind $kind,
        public Money $appliedAmount,
    ) {
        if ($label === '') {
            throw new InvalidArgumentException('A discount label cannot be empty.');
        }

        if ($appliedAmount->isNegative()) {
            throw new InvalidArgumentException('A discount applied amount cannot be negative.');
        }
    }

    public function equals(self $other): bool
    {
        return (
            $this->discountReferenceEquals($other->externalDiscountRef)
            && $other->label === $this->label
            && $other->kind === $this->kind
            && $other->appliedAmount->getCurrency()->getCurrencyCode() === $this->appliedAmount
                ->getCurrency()
                ->getCurrencyCode()
            && $other->appliedAmount->isEqualTo($this->appliedAmount)
        );
    }

    /**
     * @param Option<ExternalRef> $other
     */
    private function discountReferenceEquals(Option $other): bool
    {
        if ($this->externalDiscountRef->isSome() !== $other->isSome()) {
            return false;
        }

        if ($this->externalDiscountRef->isNone()) {
            return true;
        }

        return $this->externalDiscountRef
            ->expect('both references are Some at this point')
            ->equals($other->expect('both references are Some at this point'));
    }
}
