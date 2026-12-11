<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Financing\LenderAdvancePayloads;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Type;

/**
 * The lender ended the agreement early and took back {@see $taken}: {@see $undone} of it undoes
 * the sale and the rest, {@see self::owedAgain()}, is owed again by the customer. Serialized
 * name: `billing.lender_advance.ended_early`.
 *
 * It yields up to two {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}s: a
 * `refund_to_lender` of the undone part identified by {@see $refundTransactionId}, relieving
 * exactly the per-code {@see $undoneTaxes} you stated, and an `advance_clawback` of the part
 * owed again identified by {@see $clawbackTransactionId}. A part that is zero yields none.
 *
 * Its identity among the advance's returns, {@see self::transaction()}, is always
 * {@see $refundTransactionId}, even when nothing is undone and no refund transaction is
 * produced: the return saga keys each return on one transaction, and an ending carries both.
 */
final class LenderAdvanceEndedEarly implements SerializablePayload, AdvanceReturn, SplitsReturn
{
    /**
     * The orders the advance paid for: a copy taken on construction rather than the caller's
     * vector. An event is a fact, so a `MutableVector` the caller goes on changing must not
     * rewrite it.
     *
     * @var VectorInterface<OrderId>
     */
    public readonly VectorInterface $orderIds;

    /**
     * @param list<TaxTotal> $undoneTaxes the tax inside the undone part, one entry per code
     * @param VectorInterface<OrderId> $orderIds the orders the advance paid for, in its priority
     */
    public function __construct(
        public readonly TransactionId $refundTransactionId,
        public readonly TransactionId $clawbackTransactionId,
        public readonly Money $taken,
        public readonly Money $undone,
        public readonly array $undoneTaxes,
        public readonly ExternalRef $endingRef,
        public readonly EndingReason $reason,
        VectorInterface $orderIds,
        public readonly Instant $endedAt,
    ) {
        $this->orderIds = new Vector($orderIds->toArray());
    }

    /** The part of what the lender took back that the customer owes again. */
    public function owedAgain(): Money
    {
        return $this->taken->minus($this->undone);
    }

    public function transaction(): TransactionId
    {
        return $this->refundTransactionId;
    }

    public function returned(): Money
    {
        return $this->taken;
    }

    public function undone(): Money
    {
        return $this->undone;
    }

    public function reason(): EndingReason
    {
        return $this->reason;
    }

    public function orders(): VectorInterface
    {
        return $this->orderIds;
    }

    public function returnedAt(): Instant
    {
        return $this->endedAt;
    }

    public function kind(): AdvanceReturnKind
    {
        return AdvanceReturnKind::EarlyEnding;
    }

    /**
     * @return array{
     *     refund_transaction_id: non-empty-string,
     *     clawback_transaction_id: non-empty-string,
     *     taken: array{amount: non-empty-string, currency: non-empty-string},
     *     undone: array{amount: non-empty-string, currency: non-empty-string},
     *     undone_taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     *     ending_ref: array{provider: non-empty-string, type: string, id: string},
     *     reason: non-empty-string,
     *     order_ids: list<non-empty-string>,
     *     ended_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'refund_transaction_id' => $this->refundTransactionId->value,
            'clawback_transaction_id' => $this->clawbackTransactionId->value,
            'taken' => PayloadValues::money($this->taken),
            'undone' => PayloadValues::money($this->undone),
            'undone_taxes' => OrderingPayloads::taxBreakdown($this->undoneTaxes),
            'ending_ref' => LenderAdvancePayloads::externalRef($this->endingRef),
            'reason' => $this->reason->value,
            'order_ids' => LenderAdvancePayloads::orderIds($this->orderIds),
            'ended_at' => PayloadValues::instant($this->endedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['refund_transaction_id'] ?? null)),
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['clawback_transaction_id'] ?? null)),
            PayloadValues::moneyFrom($payload['taken'] ?? null),
            PayloadValues::moneyFrom($payload['undone'] ?? null),
            OrderingPayloads::taxBreakdownFrom($payload['undone_taxes'] ?? null),
            LenderAdvancePayloads::externalRefFrom($payload['ending_ref'] ?? null),
            EndingReason::fromString(Type\string()->coerce($payload['reason'] ?? null)),
            LenderAdvancePayloads::orderIdsFrom($payload['order_ids'] ?? null),
            PayloadValues::instantFrom($payload['ended_at'] ?? null),
        );
    }
}
