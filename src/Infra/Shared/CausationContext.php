<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The ambient "what is currently being caused" holder that turns a saga's
 * declared causation into a header on the events a command produces.
 *
 * A saga mints a causation identity and demands it back on the facts its command
 * produces (see {@see \JoelButcher\Billing\Contracts\Process\AddressedCommand::causedBy()}),
 * but a saga does not dispatch, so it cannot stamp those events itself. The
 * framework adapter closes that gap: around applying a caused command it runs the
 * work {@see self::within()} the command's causation, and the paired
 * {@see CausationMessageDecorator} stamps whatever this holder currently names
 * onto every message the aggregate records.
 *
 * This is deliberately mutable ambient state driven by the dispatch loop — one
 * holder shared between the loop and the decorator — not a value passed around
 * the domain. Tenancy is stamped the same shape by {@see TenantMessageDecorator}.
 */
final class CausationContext
{
    /** @var Option<non-empty-string> */
    private Option $current;

    public function __construct()
    {
        $this->current = None();
    }

    /**
     * The causation currently in effect, if any. {@see None} outside a caused
     * command — most events are original facts, caused by nothing.
     *
     * @return Option<non-empty-string>
     */
    public function current(): Option
    {
        return $this->current;
    }

    /**
     * Run {@see $do} with {@see $causation} as the ambient cause, restoring the
     * previous cause afterwards — even if {@see $do} throws, and nesting-safe.
     *
     * @template T
     *
     * @param non-empty-string $causation
     * @param callable(): T    $do
     *
     * @return T
     */
    public function within(string $causation, callable $do): mixed
    {
        $previous = $this->current;
        $this->current = Some($causation);

        try {
            return $do();
        } finally {
            $this->current = $previous;
        }
    }
}
