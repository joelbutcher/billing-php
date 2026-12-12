<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Financing\LenderAdvancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Type;

/**
 * The lender took back {@see $amount} of the advance while the sale stands. Yields a
 * `clawback` {@see \JoelButcher\Billing\Contracts\Ledger\Transaction} identified by
 * {@see $transactionId}. Serialized name: `billing.lender_advance.clawback_recorded`.
 */
final class LenderAdvanceClawbackRecorded implements SerializablePayload, AdvanceReturn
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
     * @param VectorInterface<OrderId> $orderIds the orders the advance paid for, in its priority
     */
    public function __construct(
        public readonly TransactionId $transactionId,
        public readonly Money $amount,
        public readonly ExternalRef $clawbackRef,
        VectorInterface $orderIds,
        public readonly Instant $recordedAt,
    ) {
        $this->orderIds = new Vector($orderIds->toArray());
    }

    public function transaction(): TransactionId
    {
        return $this->transactionId;
    }

    public function returned(): Money
    {
        return $this->amount;
    }

    public function orders(): VectorInterface
    {
        return $this->orderIds;
    }

    public function returnedAt(): Instant
    {
        return $this->recordedAt;
    }

    public function kind(): AdvanceReturnKind
    {
        return AdvanceReturnKind::Clawback;
    }

    /**
     * @return array{
     *     transaction_id: non-empty-string,
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     clawback_ref: array{provider: non-empty-string, type: string, id: string},
     *     order_ids: list<non-empty-string>,
     *     recorded_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'transaction_id' => $this->transactionId->value,
            'amount' => PayloadValues::money($this->amount),
            'clawback_ref' => LenderAdvancePayloads::externalRef($this->clawbackRef),
            'order_ids' => LenderAdvancePayloads::orderIds($this->orderIds),
            'recorded_at' => PayloadValues::instant($this->recordedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            LenderAdvancePayloads::externalRefFrom($payload['clawback_ref'] ?? null),
            LenderAdvancePayloads::orderIdsFrom($payload['order_ids'] ?? null),
            PayloadValues::instantFrom($payload['recorded_at'] ?? null),
        );
    }
}
