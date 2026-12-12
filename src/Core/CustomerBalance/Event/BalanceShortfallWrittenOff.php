<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * You gave up the receivable an order's claim was settling, so the claim is closed and no
 * later credit settles it. `$outstanding` is what the claim still had to settle, and
 * `$settled` everything credit had settled of it, so the order's saga knows how much settling
 * money it must still see before it can finish. `$reference` is the write-off you hold it
 * under; a second write-off under the same reference records nothing.
 *
 * It moves no money and posts nothing. The loss is on the order's receivable, which the
 * ledger holds: post it there as a `write_off` against the order.
 *
 * Recorded once per claim, in place of `billing.balance.shortfall_released`.
 */
final class BalanceShortfallWrittenOff implements SerializablePayload
{
    /**
     * @param non-empty-string $reference the write-off the receivable is given up under
     */
    public function __construct(
        public readonly OrderId $orderId,
        public readonly Money $outstanding,
        public readonly Money $settled,
        public readonly string $reference,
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
            'reference' => $this->reference,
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
            Type\non_empty_string()->coerce($payload['reference'] ?? null),
        );
    }
}
