<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The order behind a claim no longer needs the balance, for the `$reason` given: it was paid
 * some other way, other money reached it, the balance does not settle shortfalls, or the order
 * is final. The claim, an instruction to settle the order's receivable from credit, is closed;
 * the receivable itself is untouched and the ledger still holds it. `$outstanding` is what was still owed on it, which
 * no credit will now settle, and may be zero when credit had already settled all of it.
 * `$settled` is everything the claim was settled by, so the order's saga knows how much
 * settling money it must still see before it can finish: a release can reach the saga ahead
 * of a settlement recorded before it. Moves no money.
 *
 * Recorded once per claim.
 */
final class BalanceShortfallReleased implements SerializablePayload
{
    public function __construct(
        public readonly OrderId $orderId,
        public readonly Money $outstanding,
        public readonly Money $settled,
        public readonly ShortfallReleaseReason $reason,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order_id' => CustomerBalancePayloads::orderId($this->orderId),
            'outstanding' => PayloadValues::money($this->outstanding),
            'settled' => PayloadValues::money($this->settled),
            'reason' => CustomerBalancePayloads::releaseReason($this->reason),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            CustomerBalancePayloads::orderIdFrom($payload['order_id'] ?? null),
            PayloadValues::moneyFrom($payload['outstanding'] ?? null),
            PayloadValues::moneyFrom($payload['settled'] ?? null),
            CustomerBalancePayloads::releaseReasonFrom($payload['reason'] ?? null),
        );
    }
}
