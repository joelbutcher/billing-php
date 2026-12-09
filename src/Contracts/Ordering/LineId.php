<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use JoelButcher\Billing\Contracts\Shared\Identifier;

/**
 * Identity of an OrderLine entity within an Order. Not an aggregate root — it
 * addresses a line inside the Order stream, never a stream of its own.
 */
final readonly class LineId extends Identifier {}
