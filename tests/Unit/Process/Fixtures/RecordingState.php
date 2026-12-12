<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process\Fixtures;

/**
 * What {@see RecordingProcess} remembers: the event ids it has handled, in order.
 */
final readonly class RecordingState
{
    /** @param list<non-empty-string> $handled */
    public function __construct(
        public array $handled = [],
    ) {}
}
