<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * From {@see $effectiveFrom} on, the agent settles tax code {@see $code} with the
 * authority again, ending the principal's election: placements booked from then
 * credit the code's tax to `tax_liability:{code}`. Placements booked while the
 * election stood keep the routing they booked. Serialized name:
 * `billing.principal_terms.tax_pass_through_revoked`.
 */
final class TaxPassThroughRevoked implements SerializablePayload
{
    /**
     * @param non-empty-string $code
     */
    public function __construct(
        public readonly string $code,
        public readonly Instant $effectiveFrom,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'code' => $this->code,
            'effective_from' => PayloadValues::instant($this->effectiveFrom),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            Type\non_empty_string()->coerce($payload['code'] ?? null),
            PayloadValues::instantFrom($payload['effective_from'] ?? null),
        );
    }
}
