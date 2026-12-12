<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Core\Refunds\RefundPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The refund failed: the gateway declined or could not process it. Failure is a
 * recorded state, never an exception, and carries the provider-neutral
 * {@see GatewayError} for your records and downstream handling. A failed refund
 * moves no money and so produces no {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}.
 * Serialized name: `billing.refund.failed`.
 */
final class RefundFailed implements SerializablePayload
{
    public function __construct(
        public readonly GatewayError $error,
        public readonly Instant $failedAt,
    ) {}

    /**
     * @return array{
     *     error: array{
     *         provider: non-empty-string,
     *         code: non-empty-string,
     *         message: string,
     *         retryable: bool,
     *         provider_code: non-empty-string|null,
     *     },
     *     failed_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'error' => RefundPayloads::gatewayError($this->error),
            'failed_at' => PayloadValues::instant($this->failedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            RefundPayloads::gatewayErrorFrom($payload['error'] ?? null),
            PayloadValues::instantFrom($payload['failed_at'] ?? null),
        );
    }
}
