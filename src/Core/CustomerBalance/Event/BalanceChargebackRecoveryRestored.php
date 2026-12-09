<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The dispute behind a {@see BalanceChargebackRecovered} was won, so the recovery is
 * undone: `$restored` goes back onto the internal balance, and `$cleared` is no
 * longer owed by the customer. `$restored` is what the recovery took from the balance plus
 * whatever later credit paid towards the debt (`billing.balance.chargeback_owed_settled`), and
 * `$cleared` is the debt still outstanding. `$paidElsewhere` is what the customer paid
 * towards the debt outside the balance (`billing.balance.chargeback_owed_paid_elsewhere`), which is
 * yours to give back the way you took it. `$writtenOff` is what you gave up on
 * (`billing.balance.chargeback_owed_written_off`): the customer never paid it, so it is not given
 * back, and the restoration's postings reverse the write-off. The four always add up to the
 * claim. A restoration stored before debt could be paid elsewhere or written off reads as
 * none of either.
 *
 * Recorded at most once per recovery, so a redelivered restoration records nothing.
 * Post it with
 * {@see \JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory::forRestoration()}.
 */
final class BalanceChargebackRecoveryRestored implements SerializablePayload
{
    public readonly Money $paidElsewhere;

    public readonly Money $writtenOff;

    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function __construct(
        public readonly PaymentId $payment,
        public readonly string $dispute,
        public readonly Money $restored,
        public readonly Money $cleared,
        ?Money $paidElsewhere = null,
        ?Money $writtenOff = null,
    ) {
        $this->paidElsewhere = $paidElsewhere ?? Money::zero($restored->getCurrency());
        $this->writtenOff = $writtenOff ?? Money::zero($restored->getCurrency());
    }

    /** The whole claim the recovery answered for, now given back. */
    public function claim(): Money
    {
        return $this->restored->plus($this->cleared)->plus($this->paidElsewhere)->plus($this->writtenOff);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'payment' => $this->payment->value,
            'dispute' => $this->dispute,
            'restored' => PayloadValues::money($this->restored),
            'cleared' => PayloadValues::money($this->cleared),
            'paid_elsewhere' => PayloadValues::money($this->paidElsewhere),
            'written_off' => PayloadValues::money($this->writtenOff),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        $paidElsewhere = $payload['paid_elsewhere'] ?? null;
        $writtenOff = $payload['written_off'] ?? null;

        return new static(
            PaymentId::fromString(Type\non_empty_string()->coerce($payload['payment'] ?? null)),
            Type\non_empty_string()->coerce($payload['dispute'] ?? null),
            PayloadValues::moneyFrom($payload['restored'] ?? null),
            PayloadValues::moneyFrom($payload['cleared'] ?? null),
            $paidElsewhere === null ? null : PayloadValues::moneyFrom($paidElsewhere),
            $writtenOff === null ? null : PayloadValues::moneyFrom($writtenOff),
        );
    }
}
