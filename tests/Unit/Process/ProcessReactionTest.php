<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;

/**
 * The typed drains of a {@see ProcessReaction} when it holds more than one effect of a kind,
 * interleaved — the shape every real saga reaction has, and the one a single-effect test cannot
 * tell apart from a drain that stops early or keeps only its first entry.
 */
#[CoversClass(ProcessReaction::class)]
#[CoversClass(ProcessInput::class)]
final class ProcessReactionTest extends TestCase
{
    private static function reaction(): ProcessReaction
    {
        return ProcessReaction::forEvent(
            new ProcessStateKey(
                ProcessType::fromString('order_settlement'),
                TenantId::fromString('acme'),
                CorrelationId::fromString('corr-1'),
                'order-1',
            ),
            EventId::fromString('evt-1'),
        );
    }

    /**
     * Two of every kind, each kind's first entry preceded by an entry of another kind — so a drain
     * that breaks at the first foreign effect, or keeps only one entry, returns the wrong list.
     */
    private static function interleaved(stdClass $first, stdClass $second): ProcessReaction
    {
        return self::reaction()
            ->withNotification($first)
            ->withCancelledDeadline(DeadlineId::fromString('deadline-1'))
            ->withCommand(OrderId::fromString('order-1'), new SuspendSettlement())
            ->withScheduledDeadline(DeadlineId::fromString('deadline-2'), Instant::of(1_700_000_000))
            ->withNotification($second)
            ->withCommand(OrderId::fromString('order-2'), new ResumeSettlement());
    }

    #[Test]
    public function everyCommandIsDrainedInTheOrderItWasDecided(): void
    {
        $commands = self::interleaved(new stdClass(), new stdClass())->commands();

        self::assertSame(
            ['order-1', 'order-2'],
            Vec\map($commands, static fn(AddressedCommand $command): string => $command->target->toString()),
        );
        self::assertInstanceOf(SuspendSettlement::class, $commands[0]->command);
        self::assertInstanceOf(ResumeSettlement::class, $commands[1]->command);
    }

    #[Test]
    public function everyDeadlineInstructionIsDrainedInTheOrderItWasDecided(): void
    {
        // Cancel-then-reschedule is not reschedule-then-cancel: the order is the instruction.
        $deadlines = self::interleaved(new stdClass(), new stdClass())->deadlines();

        self::assertCount(2, $deadlines);
        self::assertTrue($deadlines[0]->id()->equals(DeadlineId::fromString('deadline-1')));
        self::assertTrue($deadlines[1]->id()->equals(DeadlineId::fromString('deadline-2')));
    }

    #[Test]
    public function everyNotificationIsDrainedInTheOrderItWasDecidedAndNothingElse(): void
    {
        $first = new stdClass();
        $second = new stdClass();

        // Identity, not count: a drain that let a command or a deadline through in place of a
        // notification would still return two entries.
        self::assertSame([$first, $second], self::interleaved($first, $second)->notifications());
    }

    #[Test]
    public function aMisfiledCommandIsRefusedWithTheReasonItCannotBePublished(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A command or deadline instruction cannot be recorded as a notification: it would be '
            . 'reclassified and applied instead of published.',
        );

        self::reaction()->withNotification(AddressedCommand::of(OrderId::fromString('order-1'), new stdClass()));
    }

    #[Test]
    public function theRecordedInstantKeepsTheEnvelopesSubSecondPrecision(): void
    {
        // The envelope records microseconds; an Instant counts nanoseconds. A deadline anchored on
        // the recording time must land on the same instant on every redelivery, and a dropped or
        // mis-scaled fraction would move it by up to a second.
        $input = new ProcessInput(
            new ProcessStateKey(
                ProcessType::fromString('order_settlement'),
                TenantId::fromString('acme'),
                CorrelationId::fromString('corr-1'),
            ),
            new Message(new stdClass(), [
                Header::EVENT_ID => 'evt-1',
                Header::TIME_OF_RECORDING => '2023-11-14 22:13:20.123456+0000',
                Header::TIME_OF_RECORDING_FORMAT => Message::TIME_OF_RECORDING_FORMAT,
            ]),
            ProcessFacts::none(),
        );

        $recordedAt = $input->recordedAt();

        self::assertSame(1_700_000_000, $recordedAt->getEpochSecond());
        self::assertSame(123_456_000, $recordedAt->getNano());
    }
}
