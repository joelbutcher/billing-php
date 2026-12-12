<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * New credit paid `$amount` of what the customer owed for a top-up chargeback the balance
 * could not cover (the `outstanding` half of the `billing.balance.chargeback_recovered` for the
 * same payment and dispute). The balance gives up `$amount`, and the customer owes that
 * much less.
 *
 * Recorded in the same write as the `billing.balance.credited` that paid it, and only while the
 * balance settles shortfalls from credit. If the dispute is later won, the restoration
 * gives this back onto the balance as well. Post it with
 * {@see \JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory::forOwedSettlement()}.
 */
final class BalanceChargebackOwedSettled implements SerializablePayload
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function __construct(
        public readonly PaymentId $payment,
        public readonly string $dispute,
        public readonly Money $amount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'payment' => $this->payment->value,
            'dispute' => $this->dispute,
            'amount' => PayloadValues::money($this->amount),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PaymentId::fromString(Type\non_empty_string()->coerce($payload['payment'] ?? null)),
            Type\non_empty_string()->coerce($payload['dispute'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
        );
    }
}
