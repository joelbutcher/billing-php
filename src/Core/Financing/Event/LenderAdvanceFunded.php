<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderAdvancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Type;

/**
 * The lender paid {@see $amount} for the orders in {@see $orderIds}, in the priority
 * they are listed. Yields a `lender_advance`
 * {@see \JoelButcher\Billing\Contracts\Ledger\Transaction} identified by
 * {@see $transactionId}. Everything a saga needs to share the advance across the
 * orders is on this event. Serialized name: `billing.lender_advance.funded`.
 */
final class LenderAdvanceFunded implements SerializablePayload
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
     * @param VectorInterface<OrderId> $orderIds
     */
    public function __construct(
        public readonly Provider $lender,
        VectorInterface $orderIds,
        public readonly Money $amount,
        public readonly ExternalRef $advanceRef,
        public readonly TransactionId $transactionId,
        public readonly Instant $fundedAt,
    ) {
        $this->orderIds = new Vector($orderIds->toArray());
    }

    /**
     * @return array{
     *     lender: non-empty-string,
     *     order_ids: list<non-empty-string>,
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     advance_ref: array{provider: non-empty-string, type: string, id: string},
     *     transaction_id: non-empty-string,
     *     funded_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'lender' => $this->lender->value,
            'order_ids' => LenderAdvancePayloads::orderIds($this->orderIds),
            'amount' => PayloadValues::money($this->amount),
            'advance_ref' => LenderAdvancePayloads::externalRef($this->advanceRef),
            'transaction_id' => $this->transactionId->value,
            'funded_at' => PayloadValues::instant($this->fundedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            LenderAdvancePayloads::lenderFrom($payload['lender'] ?? null),
            LenderAdvancePayloads::orderIdsFrom($payload['order_ids'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            LenderAdvancePayloads::externalRefFrom($payload['advance_ref'] ?? null),
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            PayloadValues::instantFrom($payload['funded_at'] ?? null),
        );
    }
}
