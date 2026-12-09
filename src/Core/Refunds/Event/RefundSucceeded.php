<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The refund settled: the money went back to the payer through the gateway, or
 * onto their stored balance. This is the only refund outcome that yields a ledger
 * fact: {@see $transactionId} identifies the one immutable
 * {@see \JoelButcher\Billing\Contracts\Ledger\Transaction} the refund produces, a
 * `Refund` or a `RefundToBalance` depending on the route (built by
 * {@see \JoelButcher\Billing\Core\Refunds\RefundTransactionFactory}).
 * Serialized name: `billing.refund.succeeded`.
 */
final class RefundSucceeded implements SerializablePayload
{
    public function __construct(
        public readonly TransactionId $transactionId,
        public readonly Instant $occurredAt,
    ) {}

    /**
     * @return array{transaction_id: non-empty-string, occurred_at: array{second: int, nano: int}}
     */
    public function toPayload(): array
    {
        return [
            'transaction_id' => $this->transactionId->value,
            'occurred_at' => PayloadValues::instant($this->occurredAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
        );
    }
}
