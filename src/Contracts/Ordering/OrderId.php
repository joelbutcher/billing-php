<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;

final readonly class OrderId extends AggregateRootIdentifier {}
