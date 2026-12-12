<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies a Refund aggregate stream. Extends {@see AggregateRootIdentifier}
 * so it satisfies EventSauce's `AggregateRootId` and can address a refund stream
 * directly through {@see RefundRepository}.
 */
final readonly class RefundId extends AggregateRootIdentifier {}
