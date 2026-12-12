<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The read-side question a saga needs answered before it can handle a message,
 * returned from {@see ProcessManager::requires()}. Your runner resolves it and hands the
 * answer in as {@see ProcessFacts}.
 *
 * It names the bound as well as the orders ({@see FactKind}), because on an order funded
 * by more than one source the outstanding amount and one source's allocation are
 * different numbers, and a runner given only order ids would have to guess.
 */
final readonly class FactRequest
{
    /**
     * @param list<OrderId> $orders
     * @param Option<non-empty-string> $fundingSource set only for {@see FactKind::AllocatedBySource}
     */
    private function __construct(
        public FactKind $kind,
        public array $orders,
        public Option $fundingSource,
    ) {}

    /** The still-unfunded part of each obligation. */
    public static function outstanding(OrderId ...$orders): self
    {
        return new self(FactKind::Outstanding, Vec\values($orders), None());
    }

    /**
     * What one funding source allocated to each obligation.
     *
     * @param string $fundingSource a {@see \JoelButcher\Billing\Contracts\Allocation\FundingSourceRef::key()};
     *                               empty is rejected, because an unnamed source cannot bound anything
     */
    public static function allocatedBy(string $fundingSource, OrderId ...$orders): self
    {
        if ($fundingSource === '') {
            throw new InvalidArgumentException('A source-specific fact request must name a funding source.');
        }

        return new self(FactKind::AllocatedBySource, Vec\values($orders), Some($fundingSource));
    }

    /**
     * The internal credit each order may draw on before a gateway is asked for anything.
     *
     * Named by order alone: the customer, the balance stream and the currency all follow
     * from the order on the read side, and a saga that carried them in state would be
     * holding a projection's job. The answer comes back as an {@see AvailableBalance},
     * which is why this bound has its own accessor on {@see ProcessFacts}.
     */
    public static function availableBalance(OrderId ...$orders): self
    {
        return new self(FactKind::AvailableBalance, Vec\values($orders), None());
    }

    /**
     * True when this request asks exactly what {@see $other} asks — same bound, same
     * source, same orders in the same priority. A saga compares its own request against
     * the one the facts were resolved for, so a runner that answered a different
     * question is caught rather than trusted.
     */
    public function matches(self $other): bool
    {
        if ($this->kind !== $other->kind || $this->source() !== $other->source()) {
            return false;
        }

        return (
            Vec\map($this->orders, static fn(OrderId $order): string => $order->value) === Vec\map(
                $other->orders,
                static fn(OrderId $order): string => $order->value,
            )
        );
    }

    /**
     * The funding source as a plain value for comparison and lookup; `null` when the bound is
     * not source-specific.
     */
    private function source(): ?string
    {
        return $this->fundingSource->unwrapOr(null);
    }

    public function isEmpty(): bool
    {
        return $this->orders === [];
    }
}
