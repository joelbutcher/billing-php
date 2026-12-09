<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Shared;

use InvalidArgumentException;
use Psl\Iter;

/**
 * Merges class-name maps (class => stored name) into one, refusing any collision.
 *
 * One EventSauce inflector names every class that reaches stored messages: events, aggregate-root
 * id types and aggregate roots. Spreading their maps into one array would let a later entry
 * silently replace an earlier one, and the inflector would then write one class under another's
 * name, or read a stored name back as the wrong class. This merge throws
 * `InvalidArgumentException` instead, when the inflector is built:
 *
 * - when a class is mapped more than once, even to the same name;
 * - when a name is claimed by two classes.
 *
 * Use it to add your own classes to the package's names, so a clash with a name the package
 * already writes fails at boot rather than in stored data:
 *
 * ```php
 * $inflector = new ExplicitlyMappedClassNameInflector(ClassNameMaps::merge(
 *     BillingClassNames::map(),
 *     [SubscriptionStarted::class => 'subscription.started'],
 * ));
 * ```
 *
 * It does not check the shape of a name. {@see EventNames::merge()} does that for event names.
 */
final class ClassNameMaps
{
    /**
     * @param array<class-string, non-empty-string> ...$maps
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
                if (Iter\contains_key($merged, $class)) {
                    throw new InvalidArgumentException("Class {$class} is mapped more than once.");
                }

                if (Iter\contains_key($seen, $name)) {
                    throw new InvalidArgumentException(
                        "Stored name \"{$name}\" is claimed by both {$seen[$name]} and {$class}.",
                    );
                }

                $merged[$class] = $name;
                $seen[$name] = $class;
            }
        }

        return $merged;
    }
}
