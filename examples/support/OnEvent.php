<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Closure;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;

/**
 * Runs a callback for one event type: the shape of an application's own event handler,
 * such as "open an allocation when an order is placed".
 *
 * @template T of object
 */
final readonly class OnEvent implements MessageConsumer
{
    /**
     * @param class-string<T>          $event
     * @param Closure(T, Message): void $handler
     */
    public function __construct(
        private string $event,
        private Closure $handler,
    ) {}

    public function handle(Message $message): void
    {
        $payload = $message->payload();

        if ($payload instanceof $this->event) {
            ($this->handler)($payload, $message);
        }
    }
}
