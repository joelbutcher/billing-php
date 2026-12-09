<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;

/**
 * The network's own id for this transaction, as reported by the gateway.
 *
 * Recorded because every later merchant-initiated charge against the same stored
 * credential has to reference the transaction the credential was agreed in; without
 * it, the chain the schemes require cannot be built.
 *
 * Its own event rather than a field on `billing.payment.captured`: the id is issued by the
 * scheme and reported separately, sometimes on authorization rather than capture, and
 * widening the hottest event in the context to carry an optional value it usually
 * lacks would be worse than one small fact of its own.
 *
 * Moves no state. It is a credential the attempt was issued, not a step it took.
 */
final class PaymentNetworkTransactionRecorded implements SerializablePayload
{
    public function __construct(
        public readonly ExternalRef $networkTransaction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['network_transaction' => PaymentsPayloads::externalRef($this->networkTransaction)];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(PaymentsPayloads::externalRefFrom($payload['network_transaction'] ?? null));
    }
}
