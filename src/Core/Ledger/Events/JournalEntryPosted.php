<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;

/**
 * A balanced {@see JournalEntry} was posted to the ledger, either for a recorded
 * transaction or for a domain event such as a placement. Serialized name:
 * `billing.ledger.journal_entry_posted`.
 */
final class JournalEntryPosted implements SerializablePayload
{
    public function __construct(
        public readonly JournalEntry $entry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LedgerPayload::journalEntry($this->entry);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::journalEntryFrom($payload));
    }
}
