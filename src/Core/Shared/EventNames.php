<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Shared;

use InvalidArgumentException;
use Psl\Iter;
use Psl\Regex;

/**
 * Validates and merges the bounded contexts' event-name maps.
 *
 * Every context ships a `{Ctx}EventNames::MAP` of event class => serialized name.
 * Names follow the `billing.{aggregate}.{event}` convention (`billing.order.placed`,
 * `billing.payment.captured`) and are stored with every event, so renaming a PHP class
 * must never change them. The `billing.` prefix keeps them apart from your own events in
 * a shared event store: add a new event rather than renaming a name. A
 * malformed name, a reserved name, a class mapped twice or a name claimed twice
 * is programmer error and throws `InvalidArgumentException` when the maps are
 * merged.
 *
 * This is the event-name half of the stored-name catalogue only. A serializer or
 * repository also writes the aggregate-root id type and the aggregate type, which
 * an event map cannot name, so build the inflector you store messages with from
 * {@see \JoelButcher\Billing\Infra\Shared\BillingClassNames::inflector()},
 * which runs every context's map through this class.
 */
final class EventNames
{
    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final newline,
     * so `"billing.order.placed\n"` would pass and become a permanent identifier that never
     * equals the name it looks like.
     */
    private const string NAME_PATTERN = '/^billing\.[a-z][a-z_]*\.[a-z][a-z_]*\z/';

    /**
     * Names held for events the core has not shipped yet. No class may claim one, so when
     * the event ships it is the only meaning the name ever had.
     *
     * - `billing.balance.shortfall_refused`: a claim refused by a limit on what a balance settles.
     *
     * @var list<non-empty-string>
     */
    public const array RESERVED = ['billing.balance.shortfall_refused'];

    /**
     * @param array<class-string, non-empty-string> ...$maps one map per bounded context
     *
     * @return array<class-string, non-empty-string>
     */
    public static function merge(array ...$maps): array
    {
        /** @var array<class-string, non-empty-string> $merged */
        $merged = [];

        /** @var array<non-empty-string, class-string> $seen */
        $seen = [];

        foreach ($maps as $map) {
            foreach ($map as $class => $name) {
                if (!Regex\matches($name, self::NAME_PATTERN)) {
                    throw new InvalidArgumentException(
                        "Serialized event name \"{$name}\" for {$class} must follow the billing.{aggregate}.{event} convention.",
                    );
                }

                if (Iter\contains(self::RESERVED, $name)) {
                    throw new InvalidArgumentException(
                        "Serialized event name \"{$name}\" for {$class} is reserved for an event the core has not shipped.",
                    );
                }

                if (Iter\contains_key($merged, $class)) {
                    throw new InvalidArgumentException("Event class {$class} is mapped more than once.");
                }

                if (Iter\contains_key($seen, $name)) {
                    throw new InvalidArgumentException(
                        "Serialized event name \"{$name}\" is claimed by both {$seen[$name]} and {$class}.",
                    );
                }

                $merged[$class] = $name;
                $seen[$name] = $class;
            }
        }

        return $merged;
    }
}
