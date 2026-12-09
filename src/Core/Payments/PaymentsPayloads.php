<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Payments\StoredCredentialInitiator;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The single serialization convention for Payments value objects inside
 * EventSauce event payloads, mirroring {@see \JoelButcher\Billing\Core\Shared\PayloadValues}
 * for brick types. Every Payments event encodes its VOs through these helpers so
 * the stored wire shape is defined in exactly one place and can never drift.
 *
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type AuthorizationTermsShape array{
 *     hold_survives_partial_capture: bool,
 *     overcapture_allowance: array{amount: non-empty-string, currency: non-empty-string},
 * }
 * @phpstan-type StoredCredentialShape array{
 *     initiator: non-empty-string,
 *     initial_network_transaction: ExternalRefShape|null,
 * }
 * @phpstan-type GatewayErrorShape array{
 *     provider: non-empty-string,
 *     code: non-empty-string,
 *     message: string,
 *     retryable: bool,
 *     provider_code: non-empty-string|null,
 * }
 */
final class PaymentsPayloads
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
     * @return non-empty-string
     */
    public static function methodFamily(MethodFamily $family): string
    {
        return $family->value;
    }

    public static function methodFamilyFrom(mixed $payload): MethodFamily
    {
        return MethodFamily::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @return AuthorizationTermsShape
     */
    public static function authorizationTerms(AuthorizationTerms $terms): array
    {
        return [
            'hold_survives_partial_capture' => $terms->holdSurvivesPartialCapture,
            'overcapture_allowance' => PayloadValues::money($terms->overcaptureAllowance),
        ];
    }

    public static function authorizationTermsFrom(mixed $payload): AuthorizationTerms
    {
        $data = Type\dict(Type\string(), Type\mixed())->coerce($payload);

        return new AuthorizationTerms(
            Type\bool()->coerce($data['hold_survives_partial_capture'] ?? null),
            PayloadValues::moneyFrom($data['overcapture_allowance'] ?? null),
        );
    }

    /**
     * @return non-empty-string
     */
    public static function disputeOutcome(DisputeOutcome $outcome): string
    {
        return $outcome->value;
    }

    public static function disputeOutcomeFrom(mixed $payload): DisputeOutcome
    {
        return DisputeOutcome::from(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @param Option<OrderId> $orderId
     *
     * @return non-empty-string|null
     */
    public static function optionalOrderId(Option $orderId): ?string
    {
        return $orderId->mapOrElse(static fn(): ?string => null, static fn(OrderId $id): string => $id->value);
    }

    /**
     * @return Option<OrderId>
     */
    public static function optionalOrderIdFrom(mixed $payload): Option
    {
        return $payload === null ? None() : Some(OrderId::fromString(Type\non_empty_string()->coerce($payload)));
    }

    /**
     * @return ExternalRefShape
     */
    public static function mandateReference(MandateReference $mandate): array
    {
        return self::externalRef($mandate->ref);
    }

    public static function mandateReferenceFrom(mixed $payload): MandateReference
    {
        return new MandateReference(self::externalRefFrom($payload));
    }

    /**
     * @param Option<PaymentMethodToken> $paymentMethod
     *
     * @return ExternalRefShape|null
     */
    public static function optionalPaymentMethod(Option $paymentMethod): ?array
    {
        return $paymentMethod->mapOrElse(
            static fn(): ?array => null,
            static fn(PaymentMethodToken $method): array => self::externalRef($method->ref),
        );
    }

    /**
     * @return Option<PaymentMethodToken>
     */
    public static function optionalPaymentMethodFrom(mixed $payload): Option
    {
        return $payload === null ? None() : Some(new PaymentMethodToken(self::externalRefFrom($payload)));
    }

    /**
     * @param Option<StoredCredential> $storedCredential
     *
     * @return StoredCredentialShape|null
     */
    public static function optionalStoredCredential(Option $storedCredential): ?array
    {
        return $storedCredential->mapOrElse(
            static fn(): ?array => null,
            static fn(StoredCredential $credential): array => [
                'initiator' => $credential->initiator->value,
                'initial_network_transaction' => $credential->initialNetworkTransaction->mapOrElse(
                    static fn(): ?array => null,
                    static fn(ExternalRef $ref): array => self::externalRef($ref),
                ),
            ],
        );
    }

    /**
     * @return Option<StoredCredential>
     */
    public static function optionalStoredCredentialFrom(mixed $payload): Option
    {
        if ($payload === null) {
            return None();
        }

        $data = Type\dict(Type\string(), Type\mixed())->coerce($payload);
        $reference = $data['initial_network_transaction'] ?? null;

        return Some(
            new StoredCredential(
                StoredCredentialInitiator::from(Type\non_empty_string()->coerce($data['initiator'] ?? null)),
                $reference === null ? None() : Some(self::externalRefFrom($reference)),
            ),
        );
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
