<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Type;
use UnexpectedValueException;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * How CustomerBalance value objects are encoded in event payloads, as
 * {@see \JoelButcher\Billing\Core\Shared\PayloadValues} does for Brick types.
 *
 * Every CustomerBalance event encodes through these helpers, so each stored shape
 * is defined in one place. The shapes are written into stored events and must not
 * change.
 *
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type GatewayErrorShape array{
 *     provider: non-empty-string,
 *     code: non-empty-string,
 *     message: string,
 *     retryable: bool,
 *     provider_code: non-empty-string|null,
 * }
 */
final class CustomerBalancePayloads
{
    /**
     * @return non-empty-string
     */
    public static function orderId(OrderId $orderId): string
    {
        return $orderId->value;
    }

    public static function orderIdFrom(mixed $payload): OrderId
    {
        return OrderId::fromString(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return non-empty-string
     */
    public static function creditSource(CreditSource $source): string
    {
        return $source->value;
    }

    public static function creditSourceFrom(mixed $payload): CreditSource
    {
        return CreditSource::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return non-empty-string
     */
    public static function releaseReason(ShortfallReleaseReason $reason): string
    {
        return $reason->value;
    }

    public static function releaseReasonFrom(mixed $payload): ShortfallReleaseReason
    {
        return ShortfallReleaseReason::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * The refund a credit settles, as it appears on the wire: `null` for every
     * source that is not a refund.
     *
     * A credit origin is stored as two flat fields, `source` and `refund`, rather
     * than nested under one key, because `source` is a permanent payload key in
     * that position on stored events.
     *
     * @return non-empty-string|null
     */
    public static function refundOf(CreditOrigin $origin): ?string
    {
        return $origin->refund->mapOrElse(
            static fn(): ?string => null,
            static fn(RefundId $refund): string => $refund->value,
        );
    }

    /**
     * The top-up payment a prepayment names, as it appears on the wire: `null` when
     * the credit names none. Stored as a third flat field, `payment`, beside `source`
     * and `refund`, and absent from credits stored before it existed.
     *
     * @return non-empty-string|null
     */
    public static function paymentOf(CreditOrigin $origin): ?string
    {
        return $origin->payment->mapOrElse(
            static fn(): ?string => null,
            static fn(PaymentId $payment): string => $payment->value,
        );
    }

    /**
     * The gateway charge a cash top-up names, as it appears on the wire: `null` when
     * the credit names none. Stored as a fourth flat field, `charge`, and absent from
     * credits stored before it existed.
     *
     * @return ExternalRefShape|null
     */
    public static function chargeOf(CreditOrigin $origin): ?array
    {
        return $origin->charge->mapOrElse(
            static fn(): ?array => null,
            static fn(ExternalRef $charge): array => self::externalRef($charge),
        );
    }

    /**
     * The capture a prepayment names, as it appears on the wire: `null` when the credit
     * names none. Stored as a fifth flat field, `capture`, and absent from credits stored
     * before it existed.
     *
     * @return non-empty-string|null
     */
    public static function captureOf(CreditOrigin $origin): ?string
    {
        return $origin->capture->unwrapOr(null);
    }

    public static function creditOriginFrom(
        mixed $source,
        mixed $refund,
        mixed $payment = null,
        mixed $charge = null,
        mixed $capture = null,
    ): CreditOrigin {
        $decoded = self::creditSourceFrom($source);

        // A charge or a capture is only ever written beside the payment it belongs to, so
        // either one without it means the stored event has been corrupted, whatever its source.
        if ($payment === null && $charge !== null) {
            throw new UnexpectedValueException("A stored \"{$decoded->value}\" credit names a charge but no payment.");
        }

        if ($payment === null && $capture !== null) {
            throw new UnexpectedValueException("A stored \"{$decoded->value}\" credit names a capture but no payment.");
        }

        // A refund credit with no refund is not a shape this context can write, so
        // reading one means the stored event has been corrupted: the coercion raises
        // rather than inventing an identity.
        if ($decoded === CreditSource::RefundToBalance) {
            return CreditOrigin::refundToBalance(RefundId::fromString(Type\non_empty_string()->coerce($refund)));
        }

        // Older credits carry no payment, and decode naming none.
        if ($payment === null) {
            return CreditOrigin::of($decoded);
        }

        if ($decoded !== CreditSource::Prepayment) {
            throw new UnexpectedValueException(
                "Only a prepayment credit can name a payment, but a stored \"{$decoded->value}\" credit names one.",
            );
        }

        // Older top-ups carry no charge or capture, and decode naming none.
        return CreditOrigin::prepaymentFor(
            PaymentId::fromString(Type\non_empty_string()->coerce($payment)),
            $charge === null ? null : self::externalRefFrom($charge),
            $capture === null ? null : Type\non_empty_string()->coerce($capture),
        );
    }

    /**
     * The identity an application to an order was named by. Stored as `application`, and
     * absent from applications stored before it existed, which decode naming none.
     *
     * @return non-empty-string|null
     */
    public static function applicationFrom(mixed $payload): ?string
    {
        return $payload === null ? null : Type\non_empty_string()->coerce($payload);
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
     * @return non-empty-string
     */
    public static function withdrawalId(WithdrawalId $withdrawal): string
    {
        return $withdrawal->value;
    }

    public static function withdrawalIdFrom(mixed $payload): WithdrawalId
    {
        return WithdrawalId::fromString(Type\non_empty_string()->coerce($payload));
    }

    public static function transactionIdFrom(mixed $payload): TransactionId
    {
        return TransactionId::fromString(Type\non_empty_string()->coerce($payload));
    }

    /**
     * A gateway's refusal, in the same shape a failed refund stores it.
     *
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
        $data = Type\dict(Type\string(), Type\mixed())->coerce($payload);
        $providerCode = $data['provider_code'] ?? null;

        return new GatewayError(
            Provider::fromString(Type\non_empty_string()->coerce($data['provider'] ?? null)),
            Type\non_empty_string()->coerce($data['code'] ?? null),
            Type\string()->coerce($data['message'] ?? null),
            Type\bool()->coerce($data['retryable'] ?? null),
            $providerCode === null ? None() : Some(Type\non_empty_string()->coerce($providerCode)),
        );
    }
}
