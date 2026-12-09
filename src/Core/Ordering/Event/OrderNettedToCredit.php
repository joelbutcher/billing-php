<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The document's credits exceeded its charges, so the excess is owed back to the
 * customer rather than owed by them. Always recorded immediately after
 * {@see OrderPlaced}, which froze the amount due at zero for the same placement.
 *
 * It carries the excess as {@see OrderTotals} for the same reason `billing.order.placed`
 * does: the tax breakdown is only knowable from the draft's lines, and the lines
 * are not on this event. `credit_amount` is the gross owed back; `taxes` is the
 * tax inside it per code, positive where it is output tax to relieve and negative
 * where a charge line's tax the credit outweighed is still owed; the difference is
 * the revenue the credit reverses. Each code the document bore appears on exactly
 * one of the two events: ordinarily here, with the zero placement bearing none;
 * but when carrying them here would relieve more tax than the credit is worth,
 * on `billing.order.placed` instead — whose entry posts that relief — and `taxes` here is
 * empty ({@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy}).
 *
 * **Nothing in the core consumes this event, and the Ledger never sees it.**
 * Until a consumer reacts to `billing.order.netted_to_credit`, the customer-credit
 * liability is unbooked and any per-code tax on it is unrelieved. Turning it
 * into spendable value is a CustomerBalance credit (`CreditSource::CreditNote`),
 * and its ledger fact is built from this event by
 * {@see \JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory},
 * which carries `taxes` onto the transaction so that posting it relieves them
 * (see {@see \JoelButcher\Billing\Contracts\Ledger\PlacementPolicy}). Keeping the
 * fact apart from its disposal is what lets a consumer that has no customer
 * balance still place the invoice correctly.
 *
 * Wire shape: `credit_amount` and `taxes` use exactly the encodings of
 * `billing.order.placed`'s `amount_due` and `taxes` ({@see PayloadValues},
 * {@see OrderingPayloads::taxTotals()}).
 */
final class OrderNettedToCredit implements SerializablePayload
{
    public function __construct(
        public readonly OrderTotals $credit,
    ) {}

    /**
     * @return array{
     *     credit_amount: array{amount: non-empty-string, currency: non-empty-string},
     *     taxes: list<array{code: non-empty-string, amount: array{amount: non-empty-string, currency: non-empty-string}}>,
     * }
     */
    public function toPayload(): array
    {
        return [
            'credit_amount' => PayloadValues::money($this->credit->amountDue),
            'taxes' => OrderingPayloads::taxTotals($this->credit),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(OrderingPayloads::totalsFrom($payload['credit_amount'] ?? null, $payload['taxes'] ?? null));
    }
}
