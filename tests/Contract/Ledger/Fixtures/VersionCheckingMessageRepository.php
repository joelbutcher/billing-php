<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use Generator;
use RuntimeException;

/**
 * An in-memory message repository that refuses a version a stream already holds,
 * as a unique `(aggregate_root_id, version)` index does, writing nothing from a
 * refused batch.
 */
final class VersionCheckingMessageRepository implements MessageRepository
{
    private InMemoryMessageRepository $messages;

    /** @var array<string, true> */
    private array $written = [];

    public function __construct()
    {
        $this->messages = new InMemoryMessageRepository();
    }

    public function persist(Message ...$messages): void
    {
        $keys = [];

        foreach ($messages as $message) {
            $key = $message->aggregateRootId()?->toString() . '@' . $message->aggregateVersion();

            if (($this->written[$key] ?? false) || ($keys[$key] ?? false)) {
                throw new RuntimeException("Version conflict on {$key}.");
            }

            $keys[$key] = true;
        }

        $this->written += $keys;
        $this->messages->persist(...$messages);
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->messages->retrieveAll($id);
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        return $this->messages->retrieveAllAfterVersion($id, $aggregateRootVersion);
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        return $this->messages->paginate($cursor);
    }
}
