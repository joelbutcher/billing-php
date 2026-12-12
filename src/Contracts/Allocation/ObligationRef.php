<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What funding is allocated against: a whole order, or one line of it.
 */
final readonly class ObligationRef
{
    /**
     * @param Option<LineId> $line
     */
    private function __construct(
        public OrderId $order,
        public Option $line,
    ) {}

    public static function forOrder(OrderId $order): self
    {
        return new self($order, None());
    }

    public static function forLine(OrderId $order, LineId $line): self
    {
        return new self($order, Some($line));
    }

    public function isLineLevel(): bool
    {
        return $this->line->isSome();
    }

    /**
     * A stable key for indexing allocations by obligation. Order-level obligations
     * key on the order id alone; line-level obligations append the line id so an
     * order and any of its lines never collide.
     *
     * @return non-empty-string
     */
    public function key(): string
    {
        return $this->line->mapOrElse(
            fn(): string => $this->order->value,
            fn(LineId $line): string => "{$this->order->value}#{$line->value}",
        );
    }

    public function equals(self $other): bool
    {
        if (!$other->order->equals($this->order)) {
            return false;
        }

        return $this->line->mapOrElse(
            static fn(): bool => $other->line->isNone(),
            static fn(LineId $line): bool => $other->line->isSomeAnd(
                static fn(LineId $otherLine): bool => $line->equals($otherLine),
            ),
        );
    }
}
