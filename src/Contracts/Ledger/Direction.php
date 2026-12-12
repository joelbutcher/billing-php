<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Which way a {@see TransactionType} moves money across its {@see AccountPair}.
 *
 * A transaction amount is strictly positive, so direction cannot ride on the
 * sign: it belongs to the type. That is what lets a movement be run back along
 * the same accounts, as {@see TransactionTypes\FeeReversal} does for a fee the
 * gateway hands back and {@see TransactionTypes\PayoutReversal} for a payout it
 * pulls back from the bank.
 *
 * A type declares its account pair once, in its forward orientation, and says
 * which way it runs. A reversed movement is therefore the same pair with the
 * sides swapped (a chargeback reversal returns exactly what a chargeback took)
 * rather than a second, hand-swapped copy of the pair that could drift from the
 * first.
 *
 * That is a convention a type keeps, not one the type system enforces: nothing
 * stops a Reverse type declaring a pair that is already swapped, which would post
 * it forwards. Test a type by the sides it posts, through
 * {@see PostingContext::postingPair()}; that is the check that catches it.
 *
 * Not a wire identifier: it is never serialized. The type's wire name already
 * determines its direction.
 */
enum Direction
{
    /** The pair as declared: its debit account is debited and its credit account credited. */
    case Forward;

    /** The declared pair undone: the same two accounts, sides swapped. */
    case Reverse;

    /**
     * The pair this direction actually posts: the declared pair as-is, or with its
     * sides swapped.
     *
     * Callers posting a type use {@see PostingContext::postingPair()}, which
     * applies this to the type's own pair; calling it by hand is how a caller ends
     * up orienting one type's pair by another type's direction, or not at all.
     */
    public function orient(AccountPair $pair): AccountPair
    {
        return match ($this) {
            self::Forward => $pair,
            self::Reverse => $pair->reversed(),
        };
    }
}
