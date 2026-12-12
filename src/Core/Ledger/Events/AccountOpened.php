<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * A ledger account was referenced for the first time and is now open. Recorded
 * once per account per ledger so the chart's live account set is derivable from
 * the stream. Serialized name: `billing.ledger.account_opened`.
 */
final class AccountOpened implements SerializablePayload
{
    public function __construct(
        public readonly AccountReference $account,
    ) {}

    /**
     * @return array{type: non-empty-string, code: non-empty-string}
     */
    public function toPayload(): array
    {
        return LedgerPayload::accountReference($this->account);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::accountReferenceFrom($payload));
    }
}
