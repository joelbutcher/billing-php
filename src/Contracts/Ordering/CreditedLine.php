<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\DateTime\Instant;

/**
 * What a credit line credits: the original document, the line within it, and the
 * {@see $taxPoint} that line was supplied on.
 *
 * The tax point is here because a credit raised in a later filing period must
 * report its adjustment in *that* period while pointing at the period the tax was
 * originally declared in — the original return is never rewritten. That
 * attribution is a projection the consumer owns, and a projection can only do it
 * if the fact carries the original tax point. Recovering it by walking back to
 * the original order's placement would work, but it makes a reporting obligation
 * depend on an undocumented join, and it breaks the moment a line is credited
 * from a document whose placement is not the tax point.
 *
 * A credit line therefore has its own {@see LineId} and names its origin here,
 * rather than reusing the original line's id as its own. Two documents sharing a
 * line id reads as identity when it is only provenance.
 */
final readonly class CreditedLine
{
    public function __construct(
        public OrderId $order,
        public LineId $line,
        public Instant $taxPoint,
    ) {}

    public function equals(self $other): bool
    {
        return (
            $other->order->equals($this->order)
            && $other->line->equals($this->line)
            && $other->taxPoint->isEqualTo($this->taxPoint)
        );
    }
}
