<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Shared;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Core\Shared\PayloadValues as LedgerPayloadValues;

/**
 * The one wire shape for Brick value types inside event payloads.
 *
 * Encode every `Money` and `Instant` in an event's `toPayload()` / `fromPayload()`
 * through these helpers, including in events you add yourself:
 *
 * - Money   => ['amount' => '42.00', 'currency' => 'GBP']   (exact decimal string)
 * - Instant => ['second' => 1750000000, 'nano' => 0]         (epoch second + nano)
 *
 * These shapes are written into stored events, so they are permanent. An event
 * that encoded money its own way would leave history with two shapes for one
 * type, forever. Amounts are expected at the currency's default scale; `Money`
 * with a custom context is not supported in this version.
 *
 * The shapes are the ledger's ({@see LedgerPayloadValues}), and every method here
 * delegates to it, so billing's events and the ledger's own store money and time
 * the same way through one encoder.
 */
final class PayloadValues
{
    /**
     * @return array{amount: non-empty-string, currency: non-empty-string}
     */
    public static function money(Money $money): array
    {
        return LedgerPayloadValues::money($money);
    }

    public static function moneyFrom(mixed $payload): Money
    {
        return LedgerPayloadValues::moneyFrom($payload);
    }

    /**
     * @return array{second: int, nano: int}
     */
    public static function instant(Instant $instant): array
    {
        return LedgerPayloadValues::instant($instant);
    }

    public static function instantFrom(mixed $payload): Instant
    {
        return LedgerPayloadValues::instantFrom($payload);
    }
}
