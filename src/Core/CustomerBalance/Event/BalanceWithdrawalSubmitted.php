<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The gateway accepted the refund instruction and issued `$gatewayRef` for it. An
 * acknowledgement is not money moving: the outcome arrives later, and its webhook is
 * matched to this withdrawal by that reference. Serialized name:
 * `billing.balance.withdrawal_submitted`.
 */
final class BalanceWithdrawalSubmitted implements SerializablePayload
{
    public function __construct(
        public readonly WithdrawalId $withdrawal,
        public readonly ExternalRef $gatewayRef,
        public readonly Instant $acknowledgedAt,
    ) {}

    /**
     * @return array{
     *     withdrawal: non-empty-string,
     *     gateway_ref: array{provider: non-empty-string, type: string, id: string},
     *     acknowledged_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'withdrawal' => CustomerBalancePayloads::withdrawalId($this->withdrawal),
            'gateway_ref' => CustomerBalancePayloads::externalRef($this->gatewayRef),
            'acknowledged_at' => PayloadValues::instant($this->acknowledgedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::withdrawalIdFrom($payload['withdrawal'] ?? null),
            CustomerBalancePayloads::externalRefFrom($payload['gateway_ref'] ?? null),
            PayloadValues::instantFrom($payload['acknowledged_at'] ?? null),
        );
    }
}
