<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;

final readonly class PaymentId extends AggregateRootIdentifier {}
