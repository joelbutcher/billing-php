<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;

/**
 * Stamps `correlation_id`, the workflow a message belongs to. Nothing in the package stamps
 * it: which business flow an event is part of is your application's knowledge. Here every
 * message belongs to one flow; a real decorator reads it from the request or job context.
 */
final readonly class CorrelationDecorator implements MessageDecorator
{
    /**
     * @param non-empty-string $correlationId
     */
    public function __construct(
        private string $correlationId,
    ) {}

    public function decorate(Message $message): Message
    {
        if ($message->header(MessageHeaders::CORRELATION_ID) !== null) {
            return $message;
        }

        return $message->withHeader(MessageHeaders::CORRELATION_ID, $this->correlationId);
    }
}
