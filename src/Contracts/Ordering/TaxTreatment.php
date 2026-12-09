<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

/**
 * Whether a {@see TaxLine}'s amount sits on top of the line's subtotal or is
 * already contained within it.
 *
 * This is the discriminator that makes a line total reconcilable. Without it,
 * `2 x 20.00 less 2.00 discount with 4.00 of tax` is either 42.00 or 38.00 and
 * nothing in the data says which — so no arithmetic check is possible and a
 * wrong total cannot be distinguished from a different convention.
 *
 * Backing values are stable wire identifiers (they appear in serialized
 * `billing.order.line_added` payloads) — renaming a case must never change its value.
 * The names mirror the industry term of art: the inclusive or exclusive tax
 * behaviour payment providers offer, and the gross/net distinction every tax
 * engine draws.
 */
enum TaxTreatment: string
{
    /** Added to the subtotal: a 100.00 line with 20.00 exclusive tax totals 120.00. */
    case Exclusive = 'exclusive';

    /** Contained within the subtotal: a 120.00 line with 20.00 inclusive tax totals 120.00. */
    case Inclusive = 'inclusive';
}
