<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Core\Refunds\RefundPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * A gateway refund that had succeeded was reported failed by the provider, for example
 * because the card it went to was closed. The money is back with the merchant and still
 * owed to the customer.
 *
 * The refund's own transaction stays in the books; this fact produces a second one, a
 * `refund_reversal` identified by `$transactionId`, that takes it back out. The provider's
 * `$error` says why. Serialized name: `billing.refund.reversed`.
 */
final class RefundReversed implements SerializablePayload
{
    public function __construct(
        public readonly TransactionId $transactionId,
        public readonly GatewayError $error,
        public readonly Instant $reversedAt,
    ) {}

    /**
     * @return array{
     *     transaction_id: non-empty-string,
     *     error: array{
     *         provider: non-empty-string,
     *         code: non-empty-string,
     *         message: string,
     *         retryable: bool,
     *         provider_code: non-empty-string|null,
     *     },
     *     reversed_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'transaction_id' => $this->transactionId->value,
            'error' => RefundPayloads::gatewayError($this->error),
            'reversed_at' => PayloadValues::instant($this->reversedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            RefundPayloads::gatewayErrorFrom($payload['error'] ?? null),
            PayloadValues::instantFrom($payload['reversed_at'] ?? null),
        );
    }
}
