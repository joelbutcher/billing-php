<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * A direct-debit collection was submitted to the scheme and the window in which it was
 * expected to confirm has passed with no word either way.
 *
 * ## Why this is an alert and not a failure
 *
 * The core deliberately does **not** conclude that the collection failed. Only the
 * scheme knows: a BACS confirmation arriving days late is ordinary, and an indemnity
 * claim can arrive weeks after that. Inventing a failure here would reverse an
 * allocation that was never made, ask a customer to pay again for money that was in
 * fact collected, and leave a real confirmation with nothing left to allocate it to.
 *
 * So the collection process raises this, stays live, and goes on waiting for
 * `billing.payment.confirmed` or `billing.payment.failed`. What the consumer does with it — chase the
 * gateway, alert an operator, start a dunning sequence — is policy the core has no
 * business deciding.
 *
 * {@see $expectedBy} is the instant the window ran out, derived from the submission's
 * own envelope rather than from a clock, so a replay reproduces it exactly.
 */
final readonly class DirectDebitConfirmationOverdue
{
    public function __construct(
        public PaymentId $payment,
        public OrderId $order,
        public Money $amount,
        public Instant $expectedBy,
    ) {}
}
