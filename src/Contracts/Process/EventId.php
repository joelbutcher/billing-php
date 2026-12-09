<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use LogicException;

/**
 * The identity EventSauce gave one dispatched message — the anchor for every
 * idempotency guarantee a saga makes.
 *
 * Dispatch is at-least-once, and a runner can crash between saving process state
 * and dispatching what that state decided. Recognising "I have handled this
 * before" therefore cannot rest on the payload's *value*: two genuinely distinct
 * events can carry byte-identical payloads (the same unmatched settlement line
 * appearing in two reports), and deduplicating those would silently swallow the
 * second. Only the envelope's event id distinguishes the message itself from
 * another message that happens to look like it.
 *
 * Every {@see EffectKey} is derived from this, so a re-handled event produces
 * byte-identical effect keys and the applier can recognise work it already did.
 */
final readonly class EventId extends Identifier
{
    /**
     * Read the event id off a dispatched message.
     *
     * A message without one is an integration-wiring fault, not an expected domain
     * failure: proceeding would make redelivery indistinguishable from a new event,
     * so money could move twice.
     *
     * @throws LogicException when the message carries no event id header
     */
    public static function of(Message $message): self
    {
        $value = $message->header(Header::EVENT_ID);

        if (!is_string($value) || $value === '') {
            throw new LogicException(
                'A process cannot be made idempotent: message header "'
                . Header::EVENT_ID
                . '" must be a non-empty string.',
            );
        }

        return new self($value);
    }
}
