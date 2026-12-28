<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use Brick\Money\Money;
use DomainException;

/**
 * The money rules for a Payment attempt: amounts are strictly positive and in the
 * payment's currency, captures never pass the capture ceiling, a reversal gives back
 * only the undrawn hold, and a dispute never claims more than was settled.
 *
 * Each method returns if the amount is acceptable and throws a `DomainException`
 * otherwise. {@see PaymentPolicy} composes these into per-command checks; call those
 * rather than these directly when guarding an aggregate command.
 */
final class PaymentAmountPolicy
{
    public static function assertPositive(Money $amount, string $subject): void
    {
        if (!$amount->isPositive()) {
            throw new DomainException("{$subject} must be strictly positive.");
        }
    }

    public static function assertSameCurrency(Money $money, Money $paymentAmount): void
    {
        if ($money->getCurrency()->getCurrencyCode() !== $paymentAmount->getCurrency()->getCurrencyCode()) {
            throw new DomainException(
                "The amount currency must match the payment currency {$paymentAmount
                    ->getCurrency()
                    ->getCurrencyCode()}.",
            );
        }
    }

    public static function assertWithinCeiling(Money $capturedTotal, Money $increment, Money $ceiling): void
    {
        self::assertPositive($increment, 'A captured amount');
        self::assertDoesNotOverrun(
            $capturedTotal,
            $increment,
            $ceiling,
            'The cumulative captured amount cannot exceed the authorized amount.',
        );
    }

    /**
     * Only the undrawn part of a hold can be given back. The captured part is already money that
     * moved, so a reversal reaching into it would be a refund wearing the wrong name — and would
     * leave the hold below the captured total, a state nothing else in the aggregate expects.
     *
     * Bounded by the live authorized amount, not the capture ceiling: the ceiling adds the
     * programme's overcapture allowance, which is tolerance for a *capture* to run over, not
     * extra hold to give back. Passing the ceiling here would let a reversal release money that
     * was never placed on hold whenever the allowance is non-zero.
     *
     * Inclusive at the boundary: releasing the entire residual after a partial capture is the
     * ordinary use of a partial reversal, not an edge case.
     */
    public static function assertWithinUndrawnHold(Money $capturedTotal, Money $amount, Money $holdAmount): void
    {
        self::assertPositive($amount, 'An authorization reversal');
        self::assertDoesNotOverrun(
            $capturedTotal,
            $amount,
            $holdAmount,
            'An authorization reversal cannot exceed the undrawn part of the hold.',
        );
    }

    /**
     * The shared cumulative bound behind both capture rules: {@see self::assertWithinCeiling()}
     * (the capture ceiling) and {@see self::assertWithinUndrawnHold()} (the undrawn hold). Both
     * are running totals that only ever grow, so both are expressed as "what has already
     * accumulated, plus this increment, must not pass the ceiling."
     */
    private static function assertDoesNotOverrun(
        Money $consumed,
        Money $increment,
        Money $ceiling,
        string $message,
    ): void {
        if ($consumed->plus($increment)->isGreaterThan($ceiling)) {
            throw new DomainException($message);
        }
    }

    /**
     * A claim may reach the whole settled amount and no further.
     *
     * Nothing here is cumulative. A card dispute is multi-stage, and the lifecycle admits at
     * most one open claim at a time — `Disputed` has no outbound edges, so a second claim can
     * only be raised after the first has been resolved. A won claim returned
     * the money, so the full settled amount is genuinely exposed again and an escalation to
     * pre-arbitration may reclaim all of it; a lost claim ends the attempt outright, so no
     * further claim can be raised against it at all. Either way there is never more than one
     * claim for this bound to weigh, and accumulating across them would refuse the escalation
     * — throwing inside a message consumer on a webhook it could never handle.
     */
    public static function assertDisputeWithinSettled(Money $increment, Money $capturedTotal): void
    {
        self::assertPositive($increment, 'A dispute amount');

        if ($increment->isGreaterThan($capturedTotal)) {
            throw new DomainException('A dispute cannot exceed the captured or confirmed amount.');
        }
    }
}
