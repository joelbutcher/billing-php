<?php

declare(strict_types=1);

// Registers billing's transaction types with joelbutcher/ledger whenever Composer's autoloader starts, so a
// stream holding a billing fact replays with no boot call to forget. Registering twice is harmless.

\JoelButcher\Billing\Core\Ledger\BillingTransactionTypes::register();
