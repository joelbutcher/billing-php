<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * How money collected through a Payment is named as a funding source.
 *
 * Keyed on the payment id, and that is load-bearing for the same reason
 * {@see LenderAdvanceSource} is keyed on the advance. The gateway references
 * differ from event to event — `billing.payment.captured` carries the capture's reference,
 * `billing.payment.disputed` the dispute's — so a source keyed on either could not be
 * matched by the other, and Allocation bounds a reversal by *that source's* own net.
 * A chargeback or a refund would then be unable to name the money it must undo.
 *
 * It is also deliberately per payment, not per capture: a partially-captured
 * authorization captures twice into one source, so a later reversal can bound itself
 * with a single `allocatedBy` question rather than one question per capture.
 *
 * Shared by every saga that collects or compensates a payment, so they cannot drift
 * apart on it. Drift here would silently produce a chargeback that reverses nothing.
 */
final class CapturedPaymentSource
{
    public static function of(PaymentId $payment): FundingSourceRef
    {
        return FundingSourceRef::capturedPayment($payment->value);
    }
}
