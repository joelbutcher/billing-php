<?php

declare(strict_types=1);

// Registers billing's transaction types with joelbutcher/ledger the first time anything loads the ledger's
// registry, so a stream holding a billing fact replays with no boot call to forget, and Composer's
// autoloader loads none of billing's own classes before they are needed. Registering twice is harmless.

use Composer\Autoload\ClassLoader;
use JoelButcher\Billing\Core\Ledger\BillingTransactionTypes;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

(static function (): void {
    if (class_exists(TransactionTypeRegistry::class, false)) {
        BillingTransactionTypes::register();

        return;
    }

    spl_autoload_register(
        static function (string $class): void {
            if ($class !== TransactionTypeRegistry::class) {
                return;
            }

            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                if ($loader->loadClass($class) !== true) {
                    continue;
                }

                BillingTransactionTypes::register();

                return;
            }
        },
        prepend: true,
    );
})();
