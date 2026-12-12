<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Refunds\RefundPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

/**
 * A refund was requested against an originating charge. Recorded once the amount
 * has been validated against the charge's refundable remaining (positive, within
 * the cumulative cap). Serialized name: `billing.refund.requested`.
 *
 * {@see $route} is the fact a consumer reads to know where the money is going,
 * and — on the balance route — which balance to credit. It is on this event rather
 * than resolved later because the credit is another aggregate's job and a saga may
 * query nothing.
 *
 * {@see $line} is the order line the refund reverses, when it reverses one. A
 * single-item return from a multi-line basket needs to say which item it undoes,
 * because that is what bounds the reversal of that line's allocation; without it a
 * basket return is only ever an amount against the whole order.
 *
 * A line, not a list. One refund is one amount, so a return of two items is two
 * refunds — which is also how Allocation slices a line-level split, and how the
 * cumulative cap already handles several refunds of one charge. A single refund
 * naming several lines would need per-line amounts, i.e. a split of its own.
 *
 * {@see $taxes} is the tax the consumer stated inside the amount, once it has been
 * checked against the line's credit position. It is stored under `taxes` in the
 * one tax-breakdown shape every stored fact uses; a request stored before refunds
 * stated their tax has no `taxes` key and reads as stating none. The position it
 * was checked against is not stored: it is a fact read at request time, like the
 * charge's refundable remaining.
 *
 * The order is deliberately absent: the refund is linked to its payment, and what
 * order that payment funded is already resolved on the read side. Recording it here
 * too would give that question a second answer, which could disagree with the
 * first.
 */
final class RefundRequested implements SerializablePayload
{
    public function __construct(
        public readonly RefundedCharge $charge,
        public readonly Money $amount,
        public readonly RefundReason $reason,
        public readonly RefundRoute $route,
        /** @var Option<LineId> */
        public readonly Option $line = new None(),
        /** @var list<TaxTotal> */
        public readonly array $taxes = [],
    ) {}

    /**
     * @return array{
     *     charge: array{
     *         payment: non-empty-string,
     *         charge_transaction: non-empty-string,
     *         charge_reference: array{provider: non-empty-string, type: string, id: string},
     *         credit_note: array{provider: non-empty-string, type: string, id: string}|null,
     *     },
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     reason: non-empty-string,
     *     destination: non-empty-string,
     *     customer_balance: non-empty-string|null,
     *     line: non-empty-string|null,
     *     taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     * }
     */
    public function toPayload(): array
    {
        return [
            'charge' => RefundPayloads::refundedCharge($this->charge),
            'amount' => PayloadValues::money($this->amount),
            'reason' => RefundPayloads::refundReason($this->reason),
            'destination' => RefundPayloads::refundDestination($this->route->destination),
            'customer_balance' => RefundPayloads::customerBalanceOf($this->route),
            'line' => RefundPayloads::optionalLineId($this->line),
            'taxes' => OrderingPayloads::taxBreakdown($this->taxes),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            RefundPayloads::refundedChargeFrom($payload['charge'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            RefundPayloads::refundReasonFrom($payload['reason'] ?? null),
            RefundPayloads::refundRouteFrom($payload['destination'] ?? null, $payload['customer_balance'] ?? null),
            RefundPayloads::optionalLineIdFrom($payload['line'] ?? null),
            OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? []),
        );
    }
}
