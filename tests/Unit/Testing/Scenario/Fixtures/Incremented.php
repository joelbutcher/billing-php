<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures;

/**
 * The single event the {@see Counter} fixture aggregate records.
 */
final readonly class Incremented
{
    public function __construct(
        public int $by,
    ) {}
}
