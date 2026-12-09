<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

/**
 * Deduplication key for a command. Gateway event ids and client-supplied keys
 * flow through this type so the same logical action is applied at most once.
 */
final readonly class IdempotencyKey extends Identifier {}
