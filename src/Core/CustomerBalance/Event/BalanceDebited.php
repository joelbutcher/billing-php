<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\Some;

/**
 * Money left the internal balance for a reason other than funding an order, such
 * as paying credit back out to the customer or settling a charge your own billing
 * system raised. Funding an order records {@see BalanceAppliedToOrder} instead.
 *
 * `$charge` names the charge the debit settled when it came from `debitFor()`, and
 * is what makes debiting the same charge twice a no-op. A plain `debit()` names
 * none.
 */
final class BalanceDebited implements SerializablePayload
{
    /**
     * @param Option<ExternalRef> $charge
     */
    public function __construct(
        public readonly Money $amount,
        public readonly Option $charge = new None(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'amount' => PayloadValues::money($this->amount),
            'charge' => $this->charge->mapOrElse(
                static fn(): null => null,
                static fn(ExternalRef $charge): array => CustomerBalancePayloads::externalRef($charge),
            ),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        $charge = $payload['charge'] ?? null;

        return new static(
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            $charge === null ? new None() : Some(CustomerBalancePayloads::externalRefFrom($charge)),
        );
    }
}
