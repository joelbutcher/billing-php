<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The pricing freeze. It carries the whole of {@see OrderTotals}, not just the
 * amount due, because the tax breakdown is only knowable from the draft's lines
 * — and the draft is mutable right up until this event, while the Ledger posts
 * the placement afterwards, off the event alone. Recording the gross figure and
 * leaving the ledger to re-derive the split would mean re-reading lines that may
 * since have been superseded, for a figure that must never move once frozen.
 *
 * The payload keys are permanent: `amount_due` is the gross and `taxes` the
 * per-code breakdown, and a stored `billing.order.placed` must stay readable, so neither
 * may be renamed or reshaped.
 */
final class OrderPlaced implements SerializablePayload
{
    public function __construct(
        public readonly OrderTotals $totals,
        public readonly Instant $placedAt,
    ) {}

    /**
     * @return array{
     *     amount_due: array{amount: non-empty-string, currency: non-empty-string},
     *     taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     *     placed_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'amount_due' => PayloadValues::money($this->totals->amountDue),
            'taxes' => OrderingPayloads::taxTotals($this->totals),
            'placed_at' => PayloadValues::instant($this->placedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            OrderingPayloads::totalsFrom($payload['amount_due'] ?? null, $payload['taxes'] ?? null),
            PayloadValues::instantFrom($payload['placed_at'] ?? null),
        );
    }
}
