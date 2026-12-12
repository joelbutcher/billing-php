<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use JoelButcher\Billing\Contracts\Shared\DeadlineId;

final readonly class CancelDeadline implements DeadlineInstruction
{
    private function __construct(
        public DeadlineId $deadline,
    ) {}

    public static function of(DeadlineId $deadline): self
    {
        return new self($deadline);
    }

    public function id(): DeadlineId
    {
        return $this->deadline;
    }
}
