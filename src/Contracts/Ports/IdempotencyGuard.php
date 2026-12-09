<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports;

use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;

/**
 * Guards against reprocessing. Translated gateway commands and retried client
 * commands claim their key before acting.
 */
interface IdempotencyGuard
{
    /**
     * Atomically claim the key. Two concurrent callers with the same key must never
     * both win.
     *
     * @return bool true when the caller won the claim and should proceed;
     *              false when the key was already claimed, meaning it has been processed
     */
    public function claim(IdempotencyKey $key): bool;
}
