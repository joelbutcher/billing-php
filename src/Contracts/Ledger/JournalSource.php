<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use InvalidArgumentException;

/**
 * What a {@see JournalEntry} was posted for: a {@see Transaction} fact, or a
 * domain event such as an order placement.
 *
 * The ledger records one entry per source, so the source is its dedup key: a
 * second entry under a source already recorded is refused, and the same fact
 * cannot be posted twice.
 */
final readonly class JournalSource
{
    /** @var non-empty-string */
    public string $reference;

    private function __construct(
        public JournalSourceType $type,
        string $reference,
    ) {
        if ($reference === '') {
            throw new InvalidArgumentException('A journal source reference cannot be empty.');
        }

        $this->reference = $reference;
    }

    public static function fromTransaction(TransactionId $transactionId): self
    {
        return new self(JournalSourceType::Transaction, $transactionId->value);
    }

    /**
     * @param non-empty-string $reference an opaque, gateway-agnostic reference to the originating domain event
     */
    public static function fromEvent(string $reference): self
    {
        return new self(JournalSourceType::Event, $reference);
    }

    public function isTransaction(): bool
    {
        return $this->type === JournalSourceType::Transaction;
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->reference === $this->reference;
    }
}
