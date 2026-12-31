<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use EventSauce\EventSourcing\AggregateRoot;
use LogicException;
use Superscript\Monads\Result\Result;

/**
 * One agency placement and every reversal recorded against it, one stream
 * per placement ({@see AgencyPlacementId::forOrder()}).
 *
 * A placement is booked once, with the components the agent collected: the amount
 * owed onward to the principal, the agent's fee and commission, and the tax by
 * code. Each credit note or refund that gives some of it back is then decided
 * here before it is posted, so the reversals of one placement can never add up to
 * more than it. Post the split {@see self::reverse()} returns with
 * `AgencyPostingPolicy::postReversal()`, so the ledger entry and this stream
 * always agree.
 *
 * The stream is also the serialisation point. Two cancellations of one placement
 * handled at once collide on the stream version when they persist, and the one
 * that retries decides against what the other recorded.
 *
 * @extends AggregateRoot<AgencyPlacementId>
 */
interface AgencyPlacementAggregateRoot extends AggregateRoot
{
    /**
     * Decide how much of the placement a reversal gives back, and record it.
     *
     * The amount net of tax splits over what is left of the onward share, the fee
     * and the commission, in proportion. The tax is the transaction's own
     * breakdown, code by code. A reversal whose net, or any code's tax, is more
     * than is left after the earlier reversals comes back as an `Err` and nothing
     * is recorded, since the caller can still act on it: cap the credit, or route
     * the rest elsewhere.
     *
     * ```php
     * $decided = $placement->reverse($creditNote);
     * $placements->persist($placement);
     *
     * $decided->match(
     *     err: fn(AgencyReversalRejection $rejection) => $this->refuseCancellation($rejection),
     *     ok: fn(AgencyReversalOutcome $outcome) => $outcome->isRedelivery() ? null : $ledger->recordTransaction(
     *         $creditNote,
     *         $policy->postReversal($creditNote, $outcome->split, $chart),
     *     )->unwrap(),
     * );
     * ```
     *
     * A transaction this placement has already reversed records nothing and comes
     * back as a redelivery ({@see AgencyReversalOutcome::isRedelivery()}) with
     * the split recorded the first time, so the handler skips posting it again. A
     * different transaction under a reversed id, carrying other amounts, throws.
     * Persist the placement and post the ledger entry in one database transaction:
     * a handler that stopped between the two would read the retry as a redelivery
     * and never post it.
     *
     * @return Result<AgencyReversalOutcome, AgencyReversalRejection>
     *
     * @throws LogicException when the placement was never booked (programmer error)
     * @throws \InvalidArgumentException when the transaction reverses no supply, is in another currency, carries a
     *     negative code, or carries no breakdown against a taxed placement (programmer error)
     */
    public function reverse(Transaction $reversal): Result;
}
