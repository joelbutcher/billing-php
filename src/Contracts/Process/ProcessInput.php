<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use Brick\DateTime\LocalTime;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use LogicException;
use Psl\Type;
use Psl\Type\Exception\CoercionException;
use Superscript\Monads\Option\Option;

/**
 * Everything a saga is given to decide with: which instance it is
 * ({@see $process}), the message being handled ({@see $message}), and the
 * read-side facts the runner resolved for it beforehand ({@see $facts}).
 *
 * Bundling them is what keeps {@see ProcessManager::handle()} a pure function.
 * A handler should take everything it needs from here and never query a read
 * model, generate an id or read a clock. Identities come from
 * {@see self::derivedIdentity()} and time from {@see self::recordedAt()}, both
 * derived from the message itself, so handling a redelivered event produces the
 * same deadline ids, the same timestamps and the same effect keys as the first
 * delivery did:
 *
 * ```php
 * $deadline = DeadlineId::fromString($input->derivedIdentity('authorization-expiry'));
 *
 * $this->reaction = $input->emptyReaction()->withScheduledDeadline(
 *     $deadline,
 *     $input->recordedAt()->plus($this->authorizationWindow),
 * );
 * ```
 */
final readonly class ProcessInput
{
    public function __construct(
        public ProcessStateKey $process,
        public Message $message,
        public ProcessFacts $facts,
    ) {}

    /**
     * The envelope's event id: the seed for every effect key and every identity
     * the handler derives.
     *
     * @throws LogicException when the message carries no event id, which is broken wiring
     */
    public function eventId(): EventId
    {
        return EventId::of($this->message);
    }

    /**
     * When the message was recorded, read from its persisted header. Anchor deadlines
     * and timestamps here rather than on a clock: the header is stored with the event,
     * so a redelivery or replay computes exactly the same time.
     *
     * @throws LogicException when the message has no recording-time header, which is broken wiring
     */
    public function recordedAt(): Instant
    {
        $header = $this->message->header(Header::TIME_OF_RECORDING);

        if (!is_string($header) || $header === '') {
            throw new LogicException(
                'A process cannot time a deadline: message header "'
                . Header::TIME_OF_RECORDING
                . '" must be a non-empty string.',
            );
        }

        $recordedAt = $this->message->timeOfRecording();

        // Brick\DateTime is the package's time type across every boundary; the native
        // DateTimeImmutable EventSauce hands back never leaves this method. The envelope's
        // sub-second part is microseconds and an Instant's is nanoseconds — Brick owns that
        // scaling (LocalTime reads only the wall-clock fields, so no zone name is parsed),
        // and dropping or mis-scaling it would move every deadline anchored here.
        return Instant::of($recordedAt->getTimestamp(), LocalTime::fromNativeDateTime($recordedAt)->getNano());
    }

    /**
     * The position of the message on the stream it was recorded on, as EventSauce's
     * repository stamps it (`__aggregate_root_version`). Facts from one stream can arrive
     * out of order or more than once; comparing their versions is how a saga tells the
     * newest from a late or repeated one.
     *
     * @throws LogicException when the header is missing or not a positive integer, which is broken wiring
     *
     * @return positive-int
     */
    public function streamVersion(): int
    {
        // Coerced rather than type-checked: a store may hand the header back as a numeric
        // string, and that is the same version.
        try {
            return Type\positive_int()->coerce($this->message->header(Header::AGGREGATE_ROOT_VERSION));
        } catch (CoercionException) {
            throw new LogicException(
                'A process cannot order this fact: message header "'
                . Header::AGGREGATE_ROOT_VERSION
                . '" must be a positive integer.',
            );
        }
    }

    /**
     * Which instance within the workflow this is, if the workflow has more than one.
     *
     * @return Option<non-empty-string>
     */
    public function scope(): Option
    {
        return $this->process->scope;
    }

    /** The reaction a handler accumulates into, keyed to this event. */
    public function emptyReaction(): ProcessReaction
    {
        return ProcessReaction::forEvent($this->process, $this->eventId());
    }

    /**
     * A deterministic identity derived from this event, for a resource the handler
     * has to name (a fresh deadline). Replay-safe by construction: same event,
     * same id.
     *
     * @param non-empty-string $purpose distinguishes several identities minted for one event
     *
     * @return non-empty-string
     */
    public function derivedIdentity(string $purpose): string
    {
        return "{$this->eventId()->value}#{$purpose}";
    }
}
