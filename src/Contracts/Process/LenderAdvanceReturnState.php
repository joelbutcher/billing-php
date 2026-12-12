<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What the lender advance return saga remembers about one advance: every return it has planned,
 * the ones whose reversals are still being acknowledged, and what the advance still has allocated
 * on each stream once every reversal it has commanded lands.
 *
 * That last figure is what keeps two returns from planning against the same money. The read side
 * may not yet show a reversal this saga has commanded, so each stream's bound is the read side's
 * figure or this remembered one, whichever is lower. A plan made that way never asks a stream for
 * more than it holds, so no reversal is refused and no return waits for ever.
 */
final readonly class LenderAdvanceReturnState
{
    /**
     * @param Option<LenderAdvanceId> $advance `None` until the first return has been planned
     * @param array<non-empty-string, Money> $remaining allocation id => what the advance still has
     *                                                  there once every commanded reversal lands
     * @param list<LenderAdvanceState> $returns the returns whose reversals are still outstanding
     * @param list<non-empty-string> $planned the transaction ids of every return already planned
     */
    public function __construct(
        public Option $advance,
        public array $remaining,
        public array $returns,
        public array $planned,
    ) {}

    public static function fresh(): self
    {
        return new self(None(), [], [], []);
    }

    /** True once this return has been planned, so a redelivery plans nothing again. */
    public function hasPlanned(TransactionId $transaction): bool
    {
        return Iter\contains($this->planned, $transaction->value);
    }

    /**
     * How much a stream can give back: what the read side says this advance allocated there, or
     * what this saga knows is left after its own reversals, whichever is lower.
     */
    public function boundFor(ObligationTarget $target): ObligationTarget
    {
        $remembered = $this->remaining[$target->allocation->value] ?? null;

        if ($remembered === null || !$remembered->isLessThan($target->amount)) {
            return $target;
        }

        return new ObligationTarget($target->allocation, $target->order, $remembered);
    }

    /**
     * A return has been planned: remember it, what each stream has left after it, and, unless
     * it commanded nothing, wait for its reversals.
     *
     * @param array<non-empty-string, Money> $remaining allocation id => what is left there now
     */
    public function planned(LenderAdvanceId $advance, LenderAdvanceState $return, array $remaining): self
    {
        $transaction = $return->fact->expect('a planned return knows its transaction');

        return new self(
            Some($advance),
            [...$this->remaining, ...$remaining],
            $return->isResolved() ? $this->returns : [...$this->returns, $return],
            [...$this->planned, $transaction->value],
        );
    }

    /**
     * The outstanding return whose commands demanded `$causation`, if any.
     *
     * @return Option<LenderAdvanceState>
     */
    public function causedBy(string $causation): Option
    {
        return Option::from(Iter\search(
            $this->returns,
            static fn(LenderAdvanceState $return): bool => $return->causation->isSomeAnd(
                static fn(string $demanded): bool => $demanded === $causation,
            ),
        ));
    }

    /** The same state with `$return` replaced, and let go of once all its reversals have landed. */
    public function with(LenderAdvanceState $return): self
    {
        $transaction = $return->fact->expect('a planned return knows its transaction');
        $others = Vec\filter(
            $this->returns,
            static fn(LenderAdvanceState $held): bool => !$transaction->equals($held->fact->expect(
                'a planned return knows its transaction',
            )),
        );

        return new self(
            $this->advance,
            $this->remaining,
            $return->isResolved() ? $others : [...$others, $return],
            $this->planned,
        );
    }
}
