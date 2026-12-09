<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use Generator;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use Psl\Type;

/**
 * A message repository that stores each message as a JSON event store would:
 * serialized under the stored class names, encoded to JSON and decoded back, then
 * kept in the repository it wraps. Optionally it loses one payload key on the
 * way, as a store with a fixed column set would.
 */
final readonly class JsonRoundTripMessageRepository implements MessageRepository
{
    private ConstructingMessageSerializer $serializer;

    public function __construct(
        private MessageRepository $inner,
        private ?string $droppedPayloadKey = null,
    ) {
        $this->serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());
    }

    public function persist(Message ...$messages): void
    {
        $stored = [];

        foreach ($messages as $message) {
            $row = Type\shape([
                'headers' => Type\dict(Type\string(), Type\mixed()),
                'payload' => Type\dict(Type\string(), Type\mixed()),
            ])->coerce(json_decode(
                json_encode($this->serializer->serializeMessage($message), JSON_THROW_ON_ERROR),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ));

            if ($this->droppedPayloadKey !== null) {
                unset($row['payload'][$this->droppedPayloadKey]);
            }

            $stored[] = $this->serializer->unserializePayload($row);
        }

        $this->inner->persist(...$stored);
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->inner->retrieveAll($id);
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        return $this->inner->retrieveAllAfterVersion($id, $aggregateRootVersion);
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        return $this->inner->paginate($cursor);
    }
}
