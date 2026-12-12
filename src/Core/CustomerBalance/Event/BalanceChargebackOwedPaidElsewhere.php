<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The customer paid `$amount` of what a top-up chargeback left owed (the `outstanding` half
 * of the `billing.balance.chargeback_recovered` for the same payment and dispute) some way other than
 * this balance, such as an invoice they settled. The customer owes that much less, the
 * balance itself does not move, and no later credit settles it again. `$reference` is the
 * invoice or receipt you hold the payment under; a second record under the same reference
 * for the same recovery is a redelivery and records nothing.
 *
 * If the dispute is later won, the restoration clears only what is still owed and names this
 * amount as `paid_elsewhere`, for you to give back however you took it. Post the money you
 * received yourself; this fact is the balance's record that the debt is no longer its to
 * collect. Debt you gave up on is {@see BalanceChargebackOwedWrittenOff} instead.
 */
final class BalanceChargebackOwedPaidElsewhere implements SerializablePayload
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param non-empty-string $reference the invoice or receipt the payment is held under
     */
    public function __construct(
        public readonly PaymentId $payment,
        public readonly string $dispute,
        public readonly Money $amount,
        public readonly string $reference,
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
            'reference' => $this->reference,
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
            Type\non_empty_string()->coerce($payload['reference'] ?? null),
        );
    }
}
