<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;

/**
 * Stamps a unique {@see Header::EVENT_ID} onto every message an aggregate records, taken from
 * your {@see IdGenerator}.
 *
 * Every saga needs that header: it deduplicates redelivered messages on it and derives effect
 * keys and identities from it, and {@see \JoelButcher\Billing\Contracts\Process\EventId::of()}
 * throws on a message without one. EventSauce's `DefaultHeadersDecorator` does not set it. Some
 * message repositories assign an id when they write a row, but that changes only the stored
 * copy: the message the repository dispatches to your process runner is the one this decorator
 * chain produced, so the id belongs here.
 *
 * Compose it into the same `MessageDecoratorChain` as {@see TenantMessageDecorator}. A message
 * that already carries an event id keeps it.
 */
final readonly class EventIdMessageDecorator implements MessageDecorator
{
    public function __construct(
        private IdGenerator $ids,
    ) {}

    public function decorate(Message $message): Message
    {
        if ($message->header(Header::EVENT_ID) !== null) {
            return $message;
        }

        return $message->withHeader(Header::EVENT_ID, $this->ids->ulid());
    }
}
