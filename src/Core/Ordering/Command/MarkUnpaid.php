<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

/**
 * Record that allocation against the Order has fallen to nothing — the last
 * funding source was reversed (a chargeback, a balance application reversed, a
 * lender advance returned). Carries no amount: zero is the definition of
 * the command, not a parameter of it.
 */
final readonly class MarkUnpaid {}
