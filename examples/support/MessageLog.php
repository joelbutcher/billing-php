<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use LogicException;
use Psl\Iter;
use Psl\Vec;

/** Remembers every message dispatched, so a script can read back what was recorded. */
final class MessageLog implements MessageConsumer
{
    /** @var list<Message> */
    private array $messages = [];

    public function handle(Message $message): void
    {
        $this->messages[] = $message;
    }

    /** @return list<Message> */
    public function all(): array
    {
        return $this->messages;
    }

    /**
     * The serialized event name of every message so far, in recording order.
     *
     * @return list<string>
     */
    public function eventTypes(): array
    {
        return Vec\map($this->messages, static function (Message $message): string {
            $type = $message->header(Header::EVENT_TYPE);

            return is_string($type) ? $type : '?';
        });
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $event
     *
     * @return list<T>
     */
    public function eventsOf(string $event): array
    {
        $found = [];

        foreach ($this->messages as $message) {
            $payload = $message->payload();

            if ($payload instanceof $event) {
                $found[] = $payload;
            }
        }

        return $found;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $event
     *
     * @return T
     */
    public function last(string $event): object
    {
        $last = Iter\last($this->eventsOf($event));

        if ($last === null) {
            throw new LogicException("No {$event} has been recorded.");
        }

        return $last;
    }
}
