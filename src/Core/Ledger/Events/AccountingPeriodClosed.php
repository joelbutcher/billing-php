<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * The books for a period were signed off, and the ledger will accept nothing
 * dated before it from that moment on. Serialized name:
 * `billing.ledger.accounting_period_closed`.
 *
 * The close is a fact in the stream rather than a flag on a row, so the numbers
 * a period was signed off with can be reproduced by replaying up to this event.
 */
final class AccountingPeriodClosed implements SerializablePayload
{
    public function __construct(
        public readonly AccountingPeriod $period,
    ) {}

    /**
     * @return array{label: non-empty-string, closes_at: array{second: int, nano: int}}
     */
    public function toPayload(): array
    {
        return LedgerPayload::accountingPeriod($this->period);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::accountingPeriodFrom($payload));
    }
}
