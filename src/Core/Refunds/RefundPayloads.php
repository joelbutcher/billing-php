<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Type;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The single serialization convention for Refunds value objects inside EventSauce
 * event payloads, mirroring {@see \JoelButcher\Billing\Core\Shared\PayloadValues}
 * for brick types. Every Refund event encodes its VOs through these helpers so
 * the stored wire shape is defined in exactly one place and can never drift per
 * event.
 *
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type RefundedChargeShape array{
 *     payment: non-empty-string,
 *     charge_transaction: non-empty-string,
 *     charge_reference: ExternalRefShape,
 *     credit_note: ExternalRefShape|null,
 * }
 * @phpstan-type GatewayErrorShape array{
 *     provider: non-empty-string,
 *     code: non-empty-string,
 *     message: string,
 *     retryable: bool,
 *     provider_code: non-empty-string|null,
 * }
 */
final class RefundPayloads
{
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
     * @return RefundedChargeShape
     */
    public static function refundedCharge(RefundedCharge $linkage): array
    {
        return [
            'payment' => $linkage->payment->value,
            'charge_transaction' => $linkage->chargeTransaction->value,
            'charge_reference' => self::externalRef($linkage->chargeReference),
            'credit_note' => self::optionalExternalRef($linkage->creditNote),
        ];
    }

    public static function refundedChargeFrom(mixed $payload): RefundedCharge
    {
        $data = self::fields($payload);

        return new RefundedCharge(
            PaymentId::fromString(Type\non_empty_string()->coerce($data['payment'] ?? null)),
            TransactionId::fromString(Type\non_empty_string()->coerce($data['charge_transaction'] ?? null)),
            self::externalRefFrom($data['charge_reference'] ?? null),
            self::optionalExternalRefFrom($data['credit_note'] ?? null),
        );
    }

    /**
     * @return non-empty-string
     */
    public static function refundReason(RefundReason $reason): string
    {
        return $reason->value;
    }

    public static function refundReasonFrom(mixed $payload): RefundReason
    {
        return RefundReason::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return non-empty-string
     */
    public static function refundDestination(RefundDestination $destination): string
    {
        return $destination->value;
    }

    public static function refundDestinationFrom(mixed $payload): RefundDestination
    {
        return RefundDestination::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * The balance a route settles onto, as it appears on the wire: `null` on the
     * gateway route, which names no balance.
     *
     * The route is stored as two flat fields — `destination` plus this one —
     * rather than a nested object, because `destination` is a permanent wire field
     * in its own right and must stay where stored events carry it.
     *
     * @return non-empty-string|null
     */
    public static function customerBalanceOf(RefundRoute $route): ?string
    {
        return $route->customerBalance->mapOrElse(
            static fn(): ?string => null,
            static fn(CustomerBalanceId $balance): string => $balance->value,
        );
    }

    public static function refundRouteFrom(mixed $destination, mixed $customerBalance): RefundRoute
    {
        return match (self::refundDestinationFrom($destination)) {
            RefundDestination::Gateway => RefundRoute::toGateway(),
            // A balance destination with no balance is not a shape this context can
            // write, so reading one means the stored event has been corrupted: the
            // coercion raises rather than inventing an identity.
            RefundDestination::CustomerBalance
                => RefundRoute::toCustomerBalance(CustomerBalanceId::fromString(Type\non_empty_string()->coerce(
                $customerBalance,
            ))),
        };
    }

    /**
     * The order line a refund reverses, as it appears on the wire; `null` when the
     * refund is not dimensioned to one.
     *
     * @param Option<LineId> $line
     *
     * @return non-empty-string|null
     */
    public static function optionalLineId(Option $line): ?string
    {
        return $line->mapOrElse(static fn(): ?string => null, static fn(LineId $id): string => $id->value);
    }

    /**
     * @return Option<LineId>
     */
    public static function optionalLineIdFrom(mixed $payload): Option
    {
        return $payload === null ? None() : Some(LineId::fromString(Type\non_empty_string()->coerce($payload)));
    }

    /**
     * @return GatewayErrorShape
     */
    public static function gatewayError(GatewayError $error): array
    {
        return [
            'provider' => $error->provider->value,
            'code' => $error->code,
            'message' => $error->message,
            'retryable' => $error->retryable,
            'provider_code' => $error->providerCode->unwrapOr(null),
        ];
    }

    public static function gatewayErrorFrom(mixed $payload): GatewayError
    {
        $data = self::fields($payload);
        $providerCode = $data['provider_code'] ?? null;

        return new GatewayError(
            Provider::fromString(Type\non_empty_string()->coerce($data['provider'] ?? null)),
            Type\non_empty_string()->coerce($data['code'] ?? null),
            Type\string()->coerce($data['message'] ?? null),
            Type\bool()->coerce($data['retryable'] ?? null),
            $providerCode === null ? None() : Some(Type\non_empty_string()->coerce($providerCode)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce($payload);
    }
}
