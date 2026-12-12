<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Ledger;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyReversalPolicy;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use LogicException;
use Psl\Vec;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Ok;

/**
 * The EventSauce aggregate root behind {@see AgencyPlacementAggregateRoot}.
 *
 * It holds the booked components and every split recorded against them, keyed by
 * the reversing transaction's id. {@see AgencyReversalPolicy} decides each new
 * reversal against those splits; a refusal comes back as an `Err` and records
 * nothing.
 */
final class AgencyPlacement implements AgencyPlacementAggregateRoot
{
    /** @use AggregateRootBehaviour<AgencyPlacementId> */
    use AggregateRootBehaviour;

    private ?AgencyComponents $placed = null;

    /** @var array<non-empty-string, AgencyReversalSplit> transaction id => the split recorded for it */
    private array $reversals = [];

    /**
     * Book a placement on a new stream. Call it once per placement, when you post
     * the placement itself; booking the same id twice collides on the stream
     * version when it is persisted.
     */
    public static function book(AgencyPlacementId $id, AgencyComponents $components, Instant $bookedAt): self
    {
        $placement = new self($id);
        $placement->recordThat(new AgencyPlacementBooked($components, $bookedAt));

        return $placement;
    }

    /**
     * @return Result<AgencyReversalOutcome, AgencyReversalRejection>
     */
    public function reverse(Transaction $reversal): Result
    {
        $placed = $this->placed ?? throw new LogicException(
            "Agency placement {$this->aggregateRootId()->toString()} was never booked, so it cannot be reversed.",
        );

        $recorded = $this->reversals[$reversal->id->value] ?? null;

        if ($recorded !== null) {
            AgencyReversalPolicy::assertRedelivery($recorded, $reversal);

            return Ok(AgencyReversalOutcome::redelivered($recorded));
        }

        return AgencyReversalPolicy::decide(
            $placed,
            Vec\values($this->reversals),
            $reversal,
        )->map(function (AgencyReversalSplit $split): AgencyReversalOutcome {
            $this->recordThat(new AgencyPlacementReversed($split));

            return AgencyReversalOutcome::recorded($split);
        });
    }

    protected function applyAgencyPlacementBooked(AgencyPlacementBooked $event): void
    {
        $this->placed = $event->components;
    }

    protected function applyAgencyPlacementReversed(AgencyPlacementReversed $event): void
    {
        $this->reversals[$event->split->transaction->value] = $event->split;
    }
}
