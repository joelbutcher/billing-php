<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * Part of a line on a placed order is relieved: a credit note credits it, or a
 * refund gives it back with the tax inside it. Recorded on the original order, so
 * the order holds the one running record of how much of each line's net and of
 * each tax code is still left to relieve.
 *
 * {@see $net} and each {@see $taxes} entry are positive amounts relieved, not signed
 * lines. {@see $relievedBy} names the credit note's credit line or the refund that
 * carries the relief, and identifies it: the order records one relief per identity.
 *
 * **For a refund this reserves the relief; it does not report it.** It is recorded
 * when the refund is requested, so it bounds what is left to credit before any
 * money moves, and it stays recorded if the refund later fails. The refund's tax is
 * relieved in the ledger only when the refund succeeds, so read relieved tax from
 * the refund's transaction, not from this event.
 *
 * Serialized name: `billing.order.line_credited`.
 */
final class OrderLineCredited implements SerializablePayload
{
    /**
     * @param list<TaxTotal> $taxes
     */
    public function __construct(
        public readonly LineId $lineId,
        public readonly Money $net,
        public readonly array $taxes,
        public readonly RelievingDocument $relievedBy,
    ) {}

    /**
     * @return array{
     *     line_id: non-empty-string,
     *     net: array{amount: non-empty-string, currency: non-empty-string},
     *     taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     *     relieved_by: array{type: non-empty-string, id: non-empty-string, line: non-empty-string},
     * }
     */
    public function toPayload(): array
    {
        return [
            'line_id' => $this->lineId->value,
            'net' => PayloadValues::money($this->net),
            'taxes' => OrderingPayloads::taxBreakdown($this->taxes),
            'relieved_by' => OrderingPayloads::relievingDocument($this->relievedBy),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            LineId::fromString(Type\non_empty_string()->coerce($payload['line_id'] ?? null)),
            PayloadValues::moneyFrom($payload['net'] ?? null),
            OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? null),
            OrderingPayloads::relievingDocumentFrom($payload['relieved_by'] ?? null),
        );
    }
}
