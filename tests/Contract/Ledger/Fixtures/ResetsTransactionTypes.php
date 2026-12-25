<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use JoelButcher\Billing\Core\Ledger\BillingTransactionTypes;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use ReflectionProperty;

/**
 * For tests that register types of their own. The ledger's registry is
 * process-wide and only ever adds, so a type one test registers would still be
 * there, in random order, for the next. This puts it back to billing's own types,
 * exactly as Composer's autoloader leaves it.
 */
trait ResetsTransactionTypes
{
    private static function resetTransactionTypes(): void
    {
        self::forgetEveryTransactionType();
        BillingTransactionTypes::register();
    }

    /**
     * Empties the registry, billing's own types included, as a process that never
     * ran `bootstrap/ledger.php` would have it.
     */
    private static function forgetEveryTransactionType(): void
    {
        new ReflectionProperty(TransactionTypeRegistry::class, 'global')->setValue(null, null);
        new ReflectionProperty(TransactionTypeNames::class, 'default')->setValue(null, null);
    }
}
