<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The gateway confirmed the refund: the reserved money has left, and what the
 * customer is owed has fallen by the withdrawn amount. Post the `balance_payout`
 * the balance produces for this withdrawal when you see this fact; it is recorded
 * under `$transaction`. Serialized name: `billing.balance.withdrawal_paid`.
 */
final class BalanceWithdrawalPaid implements SerializablePayload
{
    public function __construct(
        public readonly WithdrawalId $withdrawal,
        public readonly TransactionId $transaction,
        public readonly Instant $paidAt,
    ) {}

    /**
     * @return array{
     *     withdrawal: non-empty-string,
     *     transaction: non-empty-string,
     *     paid_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'withdrawal' => CustomerBalancePayloads::withdrawalId($this->withdrawal),
            'transaction' => $this->transaction->value,
            'paid_at' => PayloadValues::instant($this->paidAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::withdrawalIdFrom($payload['withdrawal'] ?? null),
            CustomerBalancePayloads::transactionIdFrom($payload['transaction'] ?? null),
            PayloadValues::instantFrom($payload['paid_at'] ?? null),
        );
    }
}
