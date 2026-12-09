<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;

/**
 * Fixture aggregate proving AggregateRootIdentifier subclasses satisfy
 * EventSauce's AggregateRootBehaviour and repository contracts.
 *
 * @implements AggregateRoot<CheckoutId>
 */
final class Checkout implements AggregateRoot
{
    /** @use AggregateRootBehaviour<CheckoutId> */
    use AggregateRootBehaviour;

    private ?Money $captured = null;

    public static function begin(CheckoutId $id): self
    {
        return new self($id);
    }

    public function capture(Money $amount, Instant $at): void
    {
        $this->recordThat(new AmountCaptured($amount, $at));
    }

    public function captured(): ?Money
    {
        return $this->captured;
    }

    protected function applyAmountCaptured(AmountCaptured $event): void
    {
        $this->captured = $this->captured?->plus($event->amount) ?? $event->amount;
    }
}
