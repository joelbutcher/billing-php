<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The gateway declined the refund, straight away or later by webhook. The reserved
 * money is spendable again, and nothing is posted, because nothing left. A retry is
 * a new withdrawal with a new id. Serialized name: `billing.balance.withdrawal_failed`.
 */
final class BalanceWithdrawalFailed implements SerializablePayload
{
    public function __construct(
        public readonly WithdrawalId $withdrawal,
        public readonly GatewayError $error,
        public readonly Instant $failedAt,
    ) {}

    /**
     * @return array{
     *     withdrawal: non-empty-string,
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
            'withdrawal' => CustomerBalancePayloads::withdrawalId($this->withdrawal),
            'error' => CustomerBalancePayloads::gatewayError($this->error),
            'failed_at' => PayloadValues::instant($this->failedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::withdrawalIdFrom($payload['withdrawal'] ?? null),
            CustomerBalancePayloads::gatewayErrorFrom($payload['error'] ?? null),
            PayloadValues::instantFrom($payload['failed_at'] ?? null),
        );
    }
}
