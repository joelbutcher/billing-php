<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

final class PaymentInitiated implements SerializablePayload
{
    /**
     * @param Option<OrderId> $orderId
     * @param Option<PaymentMethodToken> $paymentMethod
     * @param Option<StoredCredential> $storedCredential the scheme's stored-credential context, required for
     *                                                   the recurring family and absent for the non-card ones
     */
    public function __construct(
        public readonly MethodFamily $family,
        public readonly Money $amount,
        public readonly Provider $provider,
        public readonly Option $orderId,
        public readonly Option $paymentMethod,
        public readonly Option $storedCredential = new None(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'family' => PaymentsPayloads::methodFamily($this->family),
            'amount' => PayloadValues::money($this->amount),
            'provider' => $this->provider->value,
            'order_id' => PaymentsPayloads::optionalOrderId($this->orderId),
            'payment_method' => PaymentsPayloads::optionalPaymentMethod($this->paymentMethod),
            'stored_credential' => PaymentsPayloads::optionalStoredCredential($this->storedCredential),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PaymentsPayloads::methodFamilyFrom($payload['family'] ?? null),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            Provider::fromString(Type\non_empty_string()->coerce($payload['provider'] ?? null)),
            PaymentsPayloads::optionalOrderIdFrom($payload['order_id'] ?? null),
            PaymentsPayloads::optionalPaymentMethodFrom($payload['payment_method'] ?? null),
            PaymentsPayloads::optionalStoredCredentialFrom($payload['stored_credential'] ?? null),
        );
    }
}
