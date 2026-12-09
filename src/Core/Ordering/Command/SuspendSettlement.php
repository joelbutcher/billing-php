<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

/**
 * Suspend settlement of a live Order (e.g. while financing is in flight).
 */
final readonly class SuspendSettlement {}
