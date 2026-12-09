<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Refunds\RefundPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * The gateway acknowledged the refund instruction, issuing its own reference for
 * the created refund resource. An acknowledgement is not settlement — the
 * outcome (succeeded/failed) arrives later. Serialized name:
 * `billing.refund.submitted_to_gateway`.
 */
final class RefundSubmittedToGateway implements SerializablePayload
{
    public function __construct(
        public readonly ExternalRef $gatewayRefundRef,
        public readonly Instant $submittedAt,
    ) {}

    /**
     * @return array{
     *     gateway_refund_ref: array{provider: non-empty-string, type: string, id: string},
     *     submitted_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'gateway_refund_ref' => RefundPayloads::externalRef($this->gatewayRefundRef),
            'submitted_at' => PayloadValues::instant($this->submittedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            RefundPayloads::externalRefFrom($payload['gateway_refund_ref'] ?? null),
            PayloadValues::instantFrom($payload['submitted_at'] ?? null),
        );
    }
}
