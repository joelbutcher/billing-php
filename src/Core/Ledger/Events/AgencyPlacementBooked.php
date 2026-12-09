<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * An agency placement was booked: what the agent collected for one order,
 * split into the amount owed onward to the principal, its own fee and commission,
 * and the tax by code, with who settles each code. Every later reversal of the
 * placement is decided against these components, and relieves each code's tax
 * from the account recorded here.
 *
 * `tax_settlements` is stored only when the principal settles at least one code,
 * and then lists every code. A payload without it routes every code to the agent.
 *
 * It is the tracker's record of the placement, not a ledger posting: post the
 * placement itself with `AgencyPostingPolicy::postPlacement()`.
 */
final class AgencyPlacementBooked implements SerializablePayload
{
    public function __construct(
        public readonly AgencyComponents $components,
        public readonly Instant $bookedAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'principal' => $this->components->principal->value,
            'owed_onward' => PayloadValues::money($this->components->owedOnward),
            'fee' => PayloadValues::money($this->components->fee),
            'commission' => PayloadValues::money($this->components->commission),
            'taxes' => OrderingPayloads::taxBreakdown($this->components->taxes),
            'booked_at' => PayloadValues::instant($this->bookedAt),
        ];
        $settlements = LedgerPayload::taxSettlements($this->components->taxes, $this->components->taxSettlements);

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
            new AgencyComponents(
                Provider::fromString(Type\non_empty_string()->coerce($payload['principal'] ?? null)),
                PayloadValues::moneyFrom($payload['owed_onward'] ?? null),
                PayloadValues::moneyFrom($payload['fee'] ?? null),
                PayloadValues::moneyFrom($payload['commission'] ?? null),
                OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? []),
                LedgerPayload::taxSettlementsFrom($payload['tax_settlements'] ?? null),
            ),
            PayloadValues::instantFrom($payload['booked_at'] ?? null),
        );
    }
}
