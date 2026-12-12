<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;

/**
 * A credit line was snapshotted onto a drafted corrective document, together
 * with the line it credits and that line's tax point.
 *
 * It is a distinct event from `billing.order.line_added` because it is a distinct fact:
 * an ordinary line prices something new, a credit line reverses something already
 * declared. A tax-period projection consumes only this one, and consumes it
 * whole — the adjustment, the buckets it falls in, and the period it points back
 * at are all here, so attribution needs no join.
 *
 * Serialized name: `billing.order.credit_line_added`.
 */
final class OrderCreditLineAdded implements SerializablePayload
{
    public function __construct(
        public readonly OrderLine $line,
        public readonly CreditedLine $credits,
    ) {}

    /**
     * @return array{
     *     line: array<string, mixed>,
     *     credits: array{
     *         order: non-empty-string,
     *         line: non-empty-string,
     *         tax_point: array{second: int, nano: int},
     *     },
     * }
     */
    public function toPayload(): array
    {
        return [
            'line' => OrderingPayloads::line($this->line),
            'credits' => OrderingPayloads::creditedLine($this->credits),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            OrderingPayloads::lineFrom($payload['line'] ?? null),
            OrderingPayloads::creditedLineFrom($payload['credits'] ?? null),
        );
    }
}
