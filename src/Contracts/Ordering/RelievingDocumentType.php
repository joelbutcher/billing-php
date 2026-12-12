<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

/**
 * The kind of document that relieves part of an order line: a credit note, or a
 * refund that states the line's tax. The backing values are stored in the
 * `relieved_by` key of `billing.order.line_credited`, so a case may be added but
 * never renamed.
 */
enum RelievingDocumentType: string
{
    /** A corrective order whose credit line reverses part of the line. */
    case CreditNote = 'credit_note';

    /** A refund that gives back part of the line, with the tax inside it. */
    case Refund = 'refund';
}
