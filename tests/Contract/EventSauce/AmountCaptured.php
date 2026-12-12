<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * Fixture event proving the Lane 0 serialization convention: brick values
 * encode through {@see PayloadValues}, names map through EventNames.
 */
final class AmountCaptured implements SerializablePayload
{
    public function __construct(
        public readonly Money $amount,
        public readonly Instant $capturedAt,
    ) {}

    /**
     * @return array{
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     captured_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'captured_at' => PayloadValues::instant($this->capturedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            PayloadValues::instantFrom($payload['captured_at'] ?? null),
        );
    }
}
