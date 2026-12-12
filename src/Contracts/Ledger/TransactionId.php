<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Shared\Identifier;

/**
 * Identifies a {@see Transaction} fact. A Transaction is a record, not an
 * aggregate root, so this extends {@see Identifier} (not `AggregateRootIdentifier`).
 */
final readonly class TransactionId extends Identifier {}
