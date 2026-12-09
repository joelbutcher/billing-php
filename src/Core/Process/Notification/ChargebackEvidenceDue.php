<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * A disputed payment's evidence window has run out. Informational only: the dispute stays open
 * until the scheme resolves it, and the core does not treat an elapsed window as a loss.
 */
final readonly class ChargebackEvidenceDue
{
    public function __construct(
        public PaymentId $payment,
        public OrderId $order,
        public Instant $dueAt,
    ) {}
}
