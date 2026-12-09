<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures;

use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identity for the {@see Counter} fixture aggregate used to exercise the
 * {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario} DSL.
 */
final readonly class CounterId extends AggregateRootIdentifier {}
