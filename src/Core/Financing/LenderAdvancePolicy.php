<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\VectorInterface;
use Psl\Iter;
use Psl\Str;

/**
 * Checks every money fact recorded on a lender advance. Each method returns when the fact
 * is acceptable and throws a `DomainException` saying why when it is not. Nothing is ever
 * capped: an amount the advance cannot hold is refused, so you can correct it before
 * anything is recorded.
 *
 * Every amount must be positive and in the advance's currency, and every reference must
 * name the advance's lender. The reference's provider decides which `lender_clearing`
 * account the posting reaches, so a reference from another lender would move money on
 * that lender's account.
 *
 * Two running totals are capped. Commission taken back can never exceed the commission
 * recorded. Money given back to the lender (clawbacks and refunds to the lender,
 * summed) can never exceed the advance.
 *
 * A lender sends the same fact more than once, so a reference is used once. {@see self::isRepeat()}
 * tells an exact repeat, which is recorded once, from a reference reused for something else,
 * which is refused.
 */
final class LenderAdvancePolicy
{
    /**
     * @param VectorInterface<OrderId> $orderIds
     */
    public static function assertFundable(
        Provider $lender,
        VectorInterface $orderIds,
        Money $amount,
        ExternalRef $advance,
    ): void {
        if (!$amount->isPositive()) {
            throw new DomainException('An advance must be strictly positive.');
        }

        if ($orderIds->isEmpty()) {
            throw new DomainException('An advance must pay for at least one order.');
        }

        $seen = [];

        foreach ($orderIds as $order) {
            if (Iter\contains($seen, $order->value)) {
                throw new DomainException("An advance cannot name order {$order->value} twice.");
            }

            $seen[] = $order->value;
        }

        self::assertNamesTheLender($lender, $advance, 'advance');
    }

    /**
     * Whether this fact has already been recorded under its reference.
     *
     * The same lender fact can arrive again with a new transaction id, and recording it a
     * second time would count it twice. A reference that names the same kind of fact for the
     * same amount is the same fact: it returns `true`, and the caller records nothing. A
     * reference already used for another kind of fact, or for another amount, is a different
     * fact claiming a used reference, so it is refused rather than guessed at.
     *
     * @param array<string, array{kind: non-empty-string, amount: Money}> $recorded
     *     every fact recorded on the advance so far, keyed by the id of its reference
     * @param non-empty-string $kind one of `advance`, `commission`, `commission_clawback`,
     *     `clawback` or `refund_to_lender`
     */
    public static function isRepeat(array $recorded, ExternalRef $ref, string $kind, Money $amount): bool
    {
        $earlier = $recorded[$ref->id] ?? null;

        if ($earlier === null) {
            return false;
        }

        if ($earlier['kind'] !== $kind) {
            $name = Str\replace($earlier['kind'], '_', ' ');
            $article = Iter\contains(['a', 'e', 'i', 'o', 'u'], Str\slice($name, 0, 1)) ? 'an' : 'a';

            throw new DomainException("{$ref->id} was already recorded as {$article} {$name}.");
        }

        // Currency first: Brick refuses to compare money in two currencies with an exception of
        // its own, and a reused reference in another currency is just another amount.
        if (!$earlier['amount']->getCurrency()->is($amount->getCurrency()) || !$earlier['amount']->isEqualTo($amount)) {
            throw new DomainException("{$ref->id} was already recorded as {$earlier['amount']}.");
        }

        return true;
    }

    public static function assertCommission(Provider $lender, Money $advance, Money $amount, ExternalRef $ref): void
    {
        self::assertFact($lender, $advance, $amount, $ref, 'commission');
    }

    /**
     * @param Money $commission the commission recorded on the advance so far
     * @param Money $clawedBack the commission taken back so far
     */
    public static function assertCommissionClawback(
        Provider $lender,
        Money $advance,
        Money $commission,
        Money $clawedBack,
        Money $amount,
        ExternalRef $ref,
    ): void {
        self::assertFact($lender, $advance, $amount, $ref, 'commission clawback');

        if ($clawedBack->plus($amount)->isGreaterThan($commission)) {
            throw new DomainException(
                "Commission taken back cannot exceed the {$commission} of commission recorded on the advance.",
            );
        }
    }

    /**
     * A clawback or a refund to the lender: money going back out of the advance.
     *
     * @param Money $returned what has already gone back, across every kind of return
     * @param non-empty-string $noun what is being returned, for the refusal
     */
    public static function assertReturn(
        Provider $lender,
        Money $advance,
        Money $returned,
        Money $amount,
        ExternalRef $ref,
        string $noun,
    ): void {
        self::assertFact($lender, $advance, $amount, $ref, $noun);

        if ($returned->plus($amount)->isGreaterThan($advance)) {
            throw new DomainException(
                "A {$noun} of {$amount} would give back more than the {$advance} advanced; {$returned} has gone back already.",
            );
        }
    }

    /**
     * @param non-empty-string $noun
     */
    private static function assertFact(
        Provider $lender,
        Money $advance,
        Money $amount,
        ExternalRef $ref,
        string $noun,
    ): void {
        if (!$amount->isPositive()) {
            throw new DomainException("A {$noun} must be strictly positive.");
        }

        if (!$amount->getCurrency()->is($advance->getCurrency())) {
            throw new DomainException("A {$noun} must share the advance currency.");
        }

        self::assertNamesTheLender($lender, $ref, $noun);
    }

    /**
     * The reference's provider decides which `lender_clearing` account a posting reaches, so
     * this runs before {@see self::isRepeat()}: a fact misrouted to another lender is refused,
     * never taken for a repeat of one already recorded under the same id.
     *
     * @param non-empty-string $noun
     */
    public static function assertNamesTheLender(Provider $lender, ExternalRef $ref, string $noun): void
    {
        if (!$ref->provider->equals($lender)) {
            throw new DomainException(
                "The {$noun} reference names {$ref->provider->value}, but the advance is from {$lender->value}.",
            );
        }
    }
}
