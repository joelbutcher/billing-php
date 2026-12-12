<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * Register a timeout: at {@see $at}, deliver a {@see DeadlineFired} for
 * {@see $deadline} back to the process at {@see $process}.
 *
 * ## The firing comes back to the saga, never straight to an aggregate
 *
 * It would be shorter to schedule the aggregate command the timeout is *for* — expire
 * the order, void the authorization — and have the scheduler apply it directly. That
 * is wrong, and quietly so: cancellation races with firing, cancellation at the port
 * may be best-effort, and delivery is at-least-once, so a deadline that has been
 * superseded or already acted on can still come due. A command applied straight from
 * the scheduler bypasses every check the saga has, and expires an order that was paid
 * seconds earlier.
 *
 * Routing the firing back through the process means the saga gets to compare the fired
 * {@see DeadlineId} against the one it currently holds, and only then decide. Replacing
 * a live deadline is therefore a {@see CancelDeadline} plus a schedule under a **new**
 * id — the new identity is exactly what makes the old firing recognisably stale.
 */
final readonly class ScheduleDeadline implements DeadlineInstruction
{
    private function __construct(
        public ProcessStateKey $process,
        public DeadlineId $deadline,
        public Instant $at,
    ) {}

    public static function of(ProcessStateKey $process, DeadlineId $deadline, Instant $at): self
    {
        return new self($process, $deadline, $at);
    }

    public function id(): DeadlineId
    {
        return $this->deadline;
    }

    /** The firing to deliver back to {@see $process} when the instant is reached. */
    public function firing(): DeadlineFired
    {
        return new DeadlineFired($this->deadline, $this->at);
    }
}
