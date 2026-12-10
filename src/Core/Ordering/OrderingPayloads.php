<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Currency;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocumentType;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The single serialization convention for Ordering value objects inside
 * EventSauce event payloads, mirroring {@see PayloadValues} for brick types.
 * Every Ordering event encodes its VOs through these helpers so the stored wire
 * shape is defined in exactly one place and can never drift per event.
 *
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type MoneyShape array{amount: non-empty-string, currency: non-empty-string}
 * @phpstan-type DiscountShape array{discount_ref: ExternalRefShape|null, label: string, kind: string, applied_amount: MoneyShape}
 * @phpstan-type TaxLineShape array{code: string, label: string, treatment: string, amount: MoneyShape}
 * @phpstan-type TaxTotalShape array{code: non-empty-string, amount: MoneyShape}
 */
final class OrderingPayloads
{
    /**
     * @return non-empty-string
     */
    public static function customerId(CustomerId $customerId): string
    {
        return $customerId->value;
    }

    public static function customerIdFrom(mixed $payload): CustomerId
    {
        return CustomerId::fromString(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return non-empty-string
     */
    public static function origin(OrderOrigin $origin): string
    {
        return $origin->value;
    }

    public static function originFrom(mixed $payload): OrderOrigin
    {
        return OrderOrigin::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return non-empty-string
     */
    public static function currency(Currency $currency): string
    {
        /** @var non-empty-string */
        return $currency->getCurrencyCode();
    }

    public static function currencyFrom(mixed $payload): Currency
    {
        return Currency::of(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return ExternalRefShape
     */
    public static function externalRef(ExternalRef $ref): array
    {
        return ['provider' => $ref->provider->value, 'type' => $ref->type, 'id' => $ref->id];
    }

    public static function externalRefFrom(mixed $payload): ExternalRef
    {
        $shape = Type\shape([
            'provider' => Type\non_empty_string(),
            'type' => Type\string(),
            'id' => Type\string(),
        ])->coerce($payload);

        return new ExternalRef(Provider::fromString($shape['provider']), $shape['type'], $shape['id']);
    }

    /**
     * @param Option<ExternalRef> $ref
     *
     * @return ExternalRefShape|null
     */
    public static function optionalExternalRef(Option $ref): ?array
    {
        return $ref->mapOrElse(static fn(): ?array => null, self::externalRef(...));
    }

    /**
     * @return Option<ExternalRef>
     */
    public static function optionalExternalRefFrom(mixed $payload): Option
    {
        return $payload === null ? None() : Some(self::externalRefFrom($payload));
    }

    /**
     * @return DiscountShape
     */
    public static function discount(DiscountSnapshot $discount): array
    {
        return [
            'discount_ref' => self::optionalExternalRef($discount->externalDiscountRef),
            'label' => $discount->label,
            'kind' => $discount->kind->value,
            'applied_amount' => PayloadValues::money($discount->appliedAmount),
        ];
    }

    public static function discountFrom(mixed $payload): DiscountSnapshot
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);

        return new DiscountSnapshot(
            self::optionalExternalRefFrom($data['discount_ref'] ?? null),
            Type\string()->coerce($data['label'] ?? null),
            DiscountKind::from(Type\non_empty_string()->coerce($data['kind'] ?? null)),
            PayloadValues::moneyFrom($data['applied_amount'] ?? null),
        );
    }

    /**
     * @return array{order: non-empty-string, line: non-empty-string, tax_point: array{second: int, nano: int}}
     */
    public static function creditedLine(CreditedLine $credits): array
    {
        return [
            'order' => $credits->order->value,
            'line' => $credits->line->value,
            'tax_point' => PayloadValues::instant($credits->taxPoint),
        ];
    }

    public static function creditedLineFrom(mixed $payload): CreditedLine
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);

        return new CreditedLine(
            OrderId::fromString(Type\non_empty_string()->coerce($data['order'] ?? null)),
            LineId::fromString(Type\non_empty_string()->coerce($data['line'] ?? null)),
            PayloadValues::instantFrom($data['tax_point'] ?? null),
        );
    }

    /**
     * The document that relieved part of a line, and the line within it, as
     * `{type, id, line}`.
     *
     * @return array{type: non-empty-string, id: non-empty-string, line: non-empty-string}
     */
    public static function relievingDocument(RelievingDocument $document): array
    {
        return ['type' => $document->type->value, 'id' => $document->id, 'line' => $document->line->value];
    }

    public static function relievingDocumentFrom(mixed $payload): RelievingDocument
    {
        $shape = Type\shape([
            'type' => Type\non_empty_string(),
            'id' => Type\non_empty_string(),
            'line' => Type\non_empty_string(),
        ])->coerce($payload);

        return new RelievingDocument(
            RelievingDocumentType::from($shape['type']),
            $shape['id'],
            LineId::fromString($shape['line']),
        );
    }

    /**
     * @return TaxLineShape
     */
    public static function taxLine(TaxLine $tax): array
    {
        return [
            'code' => $tax->code,
            'label' => $tax->label,
            'treatment' => $tax->treatment->value,
            'amount' => PayloadValues::money($tax->amount),
        ];
    }

    public static function taxLineFrom(mixed $payload): TaxLine
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);

        return new TaxLine(
            Type\string()->coerce($data['code'] ?? null),
            Type\string()->coerce($data['label'] ?? null),
            TaxTreatment::from(Type\non_empty_string()->coerce($data['treatment'] ?? null)),
            PayloadValues::moneyFrom($data['amount'] ?? null),
        );
    }

    /**
     * An order's per-code tax totals, as they appear on `billing.order.placed` and,
     * for the credit a netted document raises, on `billing.order.netted_to_credit`. The
     * gross is encoded separately (under `amount_due` on `billing.order.placed`), so this
     * carries only the breakdown; {@see self::totalsFrom()} puts the two back
     * together.
     *
     * @return list<TaxTotalShape>
     */
    public static function taxTotals(OrderTotals $totals): array
    {
        return self::taxBreakdown($totals->taxes);
    }

    public static function totalsFrom(mixed $amountDue, mixed $taxes): OrderTotals
    {
        return new OrderTotals(PayloadValues::moneyFrom($amountDue), self::taxBreakdownFrom($taxes));
    }

    /**
     * The one wire shape a per-code tax breakdown has, wherever it is stored:
     * `billing.order.placed`, `billing.order.netted_to_credit` and a ledger transaction's `taxes`
     * all encode it here, so a tax code and its amount can never be spelled two
     * ways in history.
     *
     * @param list<TaxTotal> $taxes
     *
     * @return list<TaxTotalShape>
     */
    public static function taxBreakdown(array $taxes): array
    {
        return Vec\map($taxes, static fn(TaxTotal $tax): array => [
            'code' => $tax->code,
            'amount' => PayloadValues::money($tax->amount),
        ]);
    }

    /**
     * @return list<TaxTotal>
     */
    public static function taxBreakdownFrom(mixed $payload): array
    {
        return Vec\map(Type\vec(Type\mixed())->coerce($payload), self::taxTotalFrom(...));
    }

    private static function taxTotalFrom(mixed $payload): TaxTotal
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);

        return new TaxTotal(
            Type\non_empty_string()->coerce($data['code'] ?? null),
            PayloadValues::moneyFrom($data['amount'] ?? null),
        );
    }

    /**
     * @return array{
     *     line_id: non-empty-string,
     *     product_ref: ExternalRefShape|null,
     *     description: string,
     *     quantity: int,
     *     unit_amount: MoneyShape,
     *     line_discounts: list<DiscountShape>,
     *     tax_lines: list<TaxLineShape>,
     *     line_total: MoneyShape,
     * }
     */
    public static function line(OrderLine $line): array
    {
        return [
            'line_id' => $line->lineId->value,
            'product_ref' => self::optionalExternalRef($line->externalProductRef),
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_amount' => PayloadValues::money($line->unitAmount),
            'line_discounts' => Vec\map($line->lineDiscounts, self::discount(...)),
            'tax_lines' => Vec\map($line->taxLines, self::taxLine(...)),
            'line_total' => PayloadValues::money($line->lineTotal),
        ];
    }

    public static function lineFrom(mixed $payload): OrderLine
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);
        $listOfMixed = Type\vec(Type\mixed());

        return new OrderLine(
            LineId::fromString(Type\non_empty_string()->coerce($data['line_id'] ?? null)),
            self::optionalExternalRefFrom($data['product_ref'] ?? null),
            Type\string()->coerce($data['description'] ?? null),
            Type\int()->coerce($data['quantity'] ?? null),
            PayloadValues::moneyFrom($data['unit_amount'] ?? null),
            Vec\map($listOfMixed->coerce($data['line_discounts'] ?? null), self::discountFrom(...)),
            Vec\map($listOfMixed->coerce($data['tax_lines'] ?? null), self::taxLineFrom(...)),
            PayloadValues::moneyFrom($data['line_total'] ?? null),
        );
    }
}
