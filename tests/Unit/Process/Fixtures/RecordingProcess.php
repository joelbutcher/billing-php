<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process\Fixtures;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use LogicException;
use Psl\Type;
use stdClass;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The smallest possible {@see ProcessManager}: it counts what it has handled and
 * emits one notification per message. Used to exercise the store contract on its
 * own, away from any domain rule.
 */
final class RecordingProcess implements ProcessManager
{
    /** @param list<non-empty-string> $handled */
    public function __construct(
        public array $handled = [],
        private ?ProcessReaction $reaction = null,
    ) {}

    public static function type(): ProcessType
    {
        return ProcessType::fromString('recording');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [stdClass::class => MessageHeaders::CORRELATION_ID];
    }

    public static function route(Message $message): ProcessRoute
    {
        return ProcessRoute::workflowItself();
    }

    /**
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        return None();
    }

    public function handle(ProcessInput $input): void
    {
        $this->handled[] = $input->eventId()->value;
        $this->reaction = $input->emptyReaction()->withNotification(new stdClass());
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('Nothing has been handled yet.');
        }

        return $this->reaction;
    }

    public function isComplete(): bool
    {
        return false;
    }

    public function state(): RecordingState
    {
        return new RecordingState($this->handled);
    }

    /**
     * Rebuild from what {@see self::state()} returned, as a store's restore closure does.
     */
    public static function restore(ProcessType $type, object $state): self
    {
        return new self(Type\instance_of(RecordingState::class)->assert($state)->handled);
    }
}
