<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * A top-up was charged back, and the balance it funded has answered for the claim.
 *
 * The claim splits in two. `$recovered` is what the internal balance still held and
 * has given up. `$outstanding` is the rest, which the customer has already spent: it
 * is now owed by the customer, and the balance never goes negative to show it. The
 * two always add up to the scheme's claim ({@see self::claim()}).
 *
 * Recorded at most once per payment and dispute, so a redelivered recovery records
 * nothing. Post it with
 * {@see \JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory::forRecovery()}.
 */
final class BalanceChargebackRecovered implements SerializablePayload
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function __construct(
        public readonly PaymentId $payment,
        public readonly string $dispute,
        public readonly Money $recovered,
        public readonly Money $outstanding,
    ) {}

    /** The whole of the scheme's claim: what the balance gave up plus what the customer owes. */
    public function claim(): Money
    {
        return $this->recovered->plus($this->outstanding);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'payment' => $this->payment->value,
            'dispute' => $this->dispute,
            'recovered' => PayloadValues::money($this->recovered),
            'outstanding' => PayloadValues::money($this->outstanding),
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
            PayloadValues::moneyFrom($payload['recovered'] ?? null),
            PayloadValues::moneyFrom($payload['outstanding'] ?? null),
        );
    }
}
