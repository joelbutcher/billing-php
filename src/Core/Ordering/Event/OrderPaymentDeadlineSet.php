<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Event;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * A payment deadline was set for a placed Order. The actual timer is owned by
 * the DeadlineScheduler port in a process manager; the Order only records the
 * deadline identity and moment so expiry can be reconciled later.
 */
final class OrderPaymentDeadlineSet implements SerializablePayload
{
    public function __construct(
        public readonly DeadlineId $deadlineId,
        public readonly Instant $deadlineAt,
    ) {}

    /**
     * @return array{deadline_id: non-empty-string, deadline_at: array{second: int, nano: int}}
     */
    public function toPayload(): array
    {
        return [
            'deadline_id' => $this->deadlineId->value,
            'deadline_at' => PayloadValues::instant($this->deadlineAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            DeadlineId::fromString(Type\non_empty_string()->coerce($payload['deadline_id'] ?? null)),
            PayloadValues::instantFrom($payload['deadline_at'] ?? null),
        );
    }
}
