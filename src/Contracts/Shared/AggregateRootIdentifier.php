<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

use EventSauce\EventSourcing\AggregateRootId;

/**
 * Base for aggregate-root identity types (OrderId, PaymentId, LedgerId, …).
 *
 * Keeps the {@see Identifier} semantics and also satisfies EventSauce's
 * {@see AggregateRootId}, so the id can be used directly with
 * `AggregateRootBehaviour` and aggregate-root repositories. Ids that do not
 * address an aggregate (`IdempotencyKey`, `Provider`, …) extend {@see Identifier}.
 */
abstract readonly class AggregateRootIdentifier extends Identifier implements AggregateRootId {}
