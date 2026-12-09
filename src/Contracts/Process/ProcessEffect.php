<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * One keyed thing a saga decided to make happen: an {@see AddressedCommand}, a
 * {@see DeadlineInstruction}, or an outbound notification.
 *
 * The {@see $key} is what makes applying it at-least-once-safe; the position in
 * {@see ProcessReaction::effects()} is what makes the *order* meaningful.
 */
final readonly class ProcessEffect
{
    public function __construct(
        public EffectKey $key,
        public object $effect,
    ) {}
}
