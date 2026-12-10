<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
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
 * {@see $gross} of what the advance paid for was undone and goes back to the lender.
 * Yields a `refund_to_lender` {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}
 * identified by {@see $transactionId}, which relieves exactly the per-code
 * {@see $taxes} you stated. Serialized name: `billing.lender_advance.refunded_to_lender`.
 */
final class LenderAdvanceRefundedToLender implements SerializablePayload, AdvanceReturn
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
     * @param list<TaxTotal> $taxes the tax inside the gross, one entry per code
     * @param VectorInterface<OrderId> $orderIds the orders the advance paid for, in its priority
     */
    public function __construct(
        public readonly TransactionId $transactionId,
        public readonly Money $gross,
        public readonly array $taxes,
        public readonly ExternalRef $refundRef,
        VectorInterface $orderIds,
        public readonly Instant $refundedAt,
    ) {
        $this->orderIds = new Vector($orderIds->toArray());
    }

    public function transaction(): TransactionId
    {
        return $this->transactionId;
    }

    public function returned(): Money
    {
        return $this->gross;
    }

    public function orders(): VectorInterface
    {
        return $this->orderIds;
    }

    public function returnedAt(): Instant
    {
        return $this->refundedAt;
    }

    public function kind(): AdvanceReturnKind
    {
        return AdvanceReturnKind::RefundToLender;
    }

    /**
     * @return array{
     *     transaction_id: non-empty-string,
     *     gross: array{amount: non-empty-string, currency: non-empty-string},
     *     taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     *     refund_ref: array{provider: non-empty-string, type: string, id: string},
     *     order_ids: list<non-empty-string>,
     *     refunded_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'transaction_id' => $this->transactionId->value,
            'gross' => PayloadValues::money($this->gross),
            'taxes' => OrderingPayloads::taxBreakdown($this->taxes),
            'refund_ref' => LenderAdvancePayloads::externalRef($this->refundRef),
            'order_ids' => LenderAdvancePayloads::orderIds($this->orderIds),
            'refunded_at' => PayloadValues::instant($this->refundedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            PayloadValues::moneyFrom($payload['gross'] ?? null),
            OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? null),
            LenderAdvancePayloads::externalRefFrom($payload['refund_ref'] ?? null),
            LenderAdvancePayloads::orderIdsFrom($payload['order_ids'] ?? null),
            PayloadValues::instantFrom($payload['refunded_at'] ?? null),
        );
    }
}
