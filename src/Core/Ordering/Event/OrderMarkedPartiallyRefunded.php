<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The Order was marked partially refunded from an external reversal fact. The
 * aggregate records the refunded total; the reversal itself lives in Allocation
 * and the Ledger.
 */
final class OrderMarkedPartiallyRefunded implements SerializablePayload
{
    public function __construct(
        public readonly Money $amountRefunded,
    ) {}

    /**
     * @return array{amount_refunded: array{amount: non-empty-string, currency: non-empty-string}}
     */
    public function toPayload(): array
    {
        return ['amount_refunded' => PayloadValues::money($this->amountRefunded)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PayloadValues::moneyFrom($payload['amount_refunded'] ?? null));
    }
}
