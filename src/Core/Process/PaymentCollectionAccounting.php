<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The money half of a payment-collection saga, shared by the authorize→capture flow and
 * the mandate-collection flow because both do exactly the same thing with money that has
 * arrived: allocate it against the one obligation the payment funds, then wait for that
 * Allocation stream to say what it did.
 *
 * Kept in one place so the two sagas cannot drift apart on it: a drift here would mean
 * one payment family allocating against a bound the other does not.
 */
final class PaymentCollectionAccounting
{
    /**
     * The obligation this payment funds, but only when the runner answered the exact
     * question the saga asked.
     *
     * `None` on any mismatch, and that is the safe answer: it means the facts resolve a
     * different bound, or could not answer for the order at all, and an allocation planned
     * on either would move money against the wrong figure. A collection flow asks about one
     * order, so exactly one target is expected — anything else is not an answer to this
     * question.
     *
     * @param Option<FactRequest> $request
     *
     * @return Option<ObligationTarget>
     */
    public static function target(ProcessInput $input, Option $request): Option
    {
        $targets = $request
            ->andThen(static fn(FactRequest $asked): Option => $input->facts->answer($asked))
            ->unwrapOr(null);

        if ($targets === null || Iter\count($targets) !== 1) {
            return None();
        }

        return Some($targets[0]);
    }

    /**
     * Offer the collected money to the obligation.
     *
     * The whole amount is offered, not the target's outstanding: the Allocation aggregate is
     * the authoritative cap enforcer — it derives remaining from its own stream and spills
     * any excess as an overpayment fact a saga then routes onward. Truncating here against a
     * possibly-stale bound would swallow that excess silently.
     */
    public static function allocate(ObligationTarget $target, PaymentId $payment, Money $amount): AllocateFunding
    {
        return new AllocateFunding(
            $target->allocation,
            CapturedPaymentSource::of($payment),
            $amount,
            FundingCapacity::exactly($amount),
        );
    }

    /**
     * Fold one Allocation fact into the collection's movement.
     *
     * Matched on the stream the fact was recorded on and the funding source it names, so
     * another source's activity on the same obligation — a deposit, an advance, a second
     * payment — can never be mistaken for this payment's. That pairing is the only reliable
     * one available: `billing.allocation.overpayment_detected` carries no obligation at all, so the
     * envelope's aggregate id is what ties a spill to the offer that caused it.
     *
     * Every fact is folded in at most once, by {@see \JoelButcher\Billing\Contracts\Process\EventId},
     * so a redelivered `billing.allocation.recorded` neither double-counts nor settles the collection
     * early. Anything unrecognised leaves the state exactly as it was.
     */
    public static function fold(
        PaymentCollectionState $state,
        ProcessInput $input,
        object $payload,
    ): PaymentCollectionState {
        if (!$payload instanceof AllocationRecorded && !$payload instanceof AllocationOverpaymentDetected) {
            return $state;
        }

        $stream = $input->message->aggregateRootId();
        $held = $state->allocation->unwrapOr(null);
        $payment = $state->payment->unwrapOr(null);

        if (
            !$stream instanceof AllocationId
            || !$held instanceof AllocationId
            || !$held->equals($stream)
            || !$payment instanceof PaymentId
            || !$payload->source->equals(CapturedPaymentSource::of($payment))
        ) {
            return $state;
        }

        $event = $input->eventId();

        if ($payload instanceof AllocationRecorded) {
            return $state->account(static fn(PendingMovement $movement): PendingMovement => $movement->record(
                $event,
                $payload->obligation,
                $payload->amount,
            ));
        }

        // The stream processed this source's offer; it simply had no room for all of it.
        // Ignoring the spill would leave the saga waiting forever on an obligation that was
        // already full, and would hide that this much of the payment never landed on an order.
        return $state->account(static fn(PendingMovement $movement): PendingMovement => $movement->spill(
            $event,
            $payload->excess,
        ));
    }
}
