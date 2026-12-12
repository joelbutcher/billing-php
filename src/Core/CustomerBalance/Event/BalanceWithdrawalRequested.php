<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The customer asked for unused balance back, and the money is reserved: it can no
 * longer be spent, but nothing has left the balance's books yet. Ask the gateway to
 * refund `$charge`, the top-up it is paid back through, when you see this fact.
 * Serialized name: `billing.balance.withdrawal_requested`.
 */
final class BalanceWithdrawalRequested implements SerializablePayload
{
    public function __construct(
        public readonly WithdrawalId $withdrawal,
        public readonly Money $amount,
        public readonly ExternalRef $charge,
    ) {}

    /**
     * @return array{
     *     withdrawal: non-empty-string,
     *     amount: array{amount: string, currency: string},
     *     charge: array{provider: non-empty-string, type: string, id: string},
     * }
     */
    public function toPayload(): array
    {
        return [
            'withdrawal' => CustomerBalancePayloads::withdrawalId($this->withdrawal),
            'amount' => PayloadValues::money($this->amount),
            'charge' => CustomerBalancePayloads::externalRef($this->charge),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::withdrawalIdFrom($payload['withdrawal'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            CustomerBalancePayloads::externalRefFrom($payload['charge'] ?? null),
        );
    }
}
