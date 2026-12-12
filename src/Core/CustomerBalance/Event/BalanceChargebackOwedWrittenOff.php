<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * You gave up `$amount` of what a top-up chargeback left owed (the `outstanding` half of the
 * `billing.balance.chargeback_recovered` for the same payment and dispute) as uncollectable. The
 * customer owes that much less, the balance itself does not move, and no later credit
 * settles it again. `$reference` is the write-off you hold it under; a second record under
 * the same reference for the same recovery is a redelivery and records nothing.
 *
 * Post it with
 * {@see \JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory::forOwedWriteOff()}.
 * If the dispute is later won, the restoration names this amount as `written_off`: the
 * customer never paid it, so there is nothing to give back, and the restoration's postings
 * reverse the write-off instead.
 */
final class BalanceChargebackOwedWrittenOff implements SerializablePayload
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param non-empty-string $reference the write-off the debt is given up under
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
