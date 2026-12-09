<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * Part or all of an agency placement was given back by one transaction, a
 * credit note or a refund, split as recorded here: so much of the principal's
 * onward share, of the agent's fee and commission, and of each tax code, each
 * code from the account its placement booked it to. `tax_settlements` is stored
 * only when the principal settles at least one code, as on the booked placement.
 *
 * The split is the one the ledger entry posts from, so summing these facts per
 * placement gives exactly what has been unwound on the ledger, and what is still
 * owed onward is the booked share less the onward shares recorded here.
 */
final class AgencyPlacementReversed implements SerializablePayload
{
    public function __construct(
        public readonly AgencyReversalSplit $split,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'transaction_id' => $this->split->transaction->value,
            'principal' => $this->split->principal->value,
            'owed_onward' => PayloadValues::money($this->split->owedOnward),
            'fee' => PayloadValues::money($this->split->fee),
            'commission' => PayloadValues::money($this->split->commission),
            'taxes' => OrderingPayloads::taxBreakdown($this->split->taxes),
        ];
        $settlements = LedgerPayload::taxSettlements($this->split->taxes, $this->split->taxSettlements);

        if ($settlements !== null) {
            $payload['tax_settlements'] = $settlements;
        }

        return $payload;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            new AgencyReversalSplit(
                TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
                Provider::fromString(Type\non_empty_string()->coerce($payload['principal'] ?? null)),
                PayloadValues::moneyFrom($payload['owed_onward'] ?? null),
                PayloadValues::moneyFrom($payload['fee'] ?? null),
                PayloadValues::moneyFrom($payload['commission'] ?? null),
                OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? []),
                LedgerPayload::taxSettlementsFrom($payload['tax_settlements'] ?? null),
            ),
        );
    }
}
