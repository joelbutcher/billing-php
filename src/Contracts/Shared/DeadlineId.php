<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Shared;

/**
 * Identifies a scheduled deadline registered with the {@see \JoelButcher\Billing\Contracts\Ports\DeadlineScheduler}
 * so a saga can cancel or replace it.
 */
final readonly class DeadlineId extends Identifier {}
