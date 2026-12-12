<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use EventSauce\EventSourcing\MessageDispatcher;
use Psl\Vec;

/**
 * A run-to-completion message queue. Persisting an aggregate enqueues its messages; the
 * first dispatch drains the queue, delivering each message to every subscriber in turn.
 * A subscriber that persists more events (a saga's command being applied, say) enqueues
 * them behind the current message instead of recursing, which is how an asynchronous bus
 * behaves too: each message is fully handled before the next one starts.
 */
final class QueuedDispatcher implements MessageDispatcher
{
    /** @var list<MessageConsumer> */
    private array $consumers;

    /** @var list<Message> */
    private array $queue = [];

    private bool $draining = false;

    public function __construct(MessageConsumer ...$consumers)
    {
        $this->consumers = Vec\values($consumers);
    }

    public function subscribe(MessageConsumer ...$consumers): void
    {
        $this->consumers = Vec\concat($this->consumers, Vec\values($consumers));
    }

    public function dispatch(Message ...$messages): void
    {
        $this->queue = Vec\concat($this->queue, Vec\values($messages));

        if ($this->draining) {
            return;
        }

        $this->draining = true;

        try {
            while ($this->queue !== []) {
                $message = $this->queue[0];
                $this->queue = Vec\drop($this->queue, 1);

                foreach ($this->consumers as $consumer) {
                    $consumer->handle($message);
                }
            }
        } finally {
            $this->draining = false;
        }
    }
}
