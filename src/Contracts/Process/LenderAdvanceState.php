<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Dict;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a lender-advance saga remembers about the one money fact it moves: an advance shared
 * across its orders, or one return taken back out of them. Both the lender advance saga and
 * the lender advance return saga keep it.
 *
 * A saga starts from its fact and nothing else, so the state is empty until that fact is
 * handled and then records everything at once: the advance, what the lender said moved, what
 * was actually commanded, and one movement per Allocation stream commanded. The saga stays
 * open until every one of those movements is exactly accounted for by the stream it went to,
 * because Allocation may cap or spill what it was offered.
 */
final readonly class LenderAdvanceState
{
    /**
     * For an early ending, the part of what the lender took back that undid the sale; the rest
     * is owed again. Added after states were first stored, so a state stored before it decodes
     * with this as `None`, as for every return that is not an early ending.
     *
     * @var Option<Money>
     */
    public Option $undone;

    /**
     * For an early ending, why the agreement ended. `None` for anything else, and for a state
     * stored before early endings existed.
     *
     * @var Option<EndingReason>
     */
    public Option $reason;

    /**
     * @param Option<LenderAdvanceId> $advance `None` until the saga's fact has been handled
     * @param Option<TransactionId> $fact the ledger transaction of that fact: the advance, or the return
     * @param array<non-empty-string, PendingMovement> $awaiting allocation id => movement, outstanding
     * @param array<non-empty-string, PendingMovement> $settled allocation id => movement, fully accounted
     * @param Option<Money> $claimed what the lender's fact said moved: the advance, or the return
     * @param Option<Money> $commanded what was actually commanded. Less than {@see $claimed} when a
     *                                 return asks for more than the advance still has allocated
     * @param Option<Instant> $movedAt when the lender's fact said it moved
     * @param Option<non-empty-string> $causation the identity every fact acknowledging this saga's
     *                                            commands must carry back; `None` when it demands none
     * @param Option<AdvanceReturnKind> $kind for a return, whether the lender clawed the money back
     *                                        or the sale was undone; `None` for an advance
     * @param Option<Money>|null $undone for an early ending, the part of {@see $claimed} that undid
     *                                   the sale; `None` for anything else
     * @param Option<EndingReason>|null $reason for an early ending, why the agreement ended;
     *                                          `None` for anything else
     */
    public function __construct(
        public Option $advance,
        public Option $fact,
        public array $awaiting,
        public array $settled,
        public Option $claimed,
        public Option $commanded,
        public Option $movedAt,
        public Option $causation,
        public Option $kind,
        ?Option $undone = null,
        ?Option $reason = null,
    ) {
        $this->undone = $undone ?? None();
        $this->reason = $reason ?? None();
    }

    public static function fresh(): self
    {
        return new self(None(), None(), [], [], None(), None(), None(), None(), None(), None(), None());
    }

    /**
     * Commands are out, and these streams owe an accounting. With nothing awaited the saga is
     * resolved at once.
     *
     * @param array<non-empty-string, PendingMovement> $awaiting allocation id => movement
     * @param Money $claimed what the lender said moved, kept even when less could be commanded,
     *                       so the shortfall survives into the notification
     * @param non-empty-string|null $causation the identity the commands demand back, if any
     * @param AdvanceReturnKind|null $kind the kind of return, for a return; null for an advance
     * @param Money|null $undone for an early ending, the part of `$claimed` that undid the sale
     * @param EndingReason|null $reason for an early ending, why the agreement ended
     */
    public function moving(
        LenderAdvanceId $advance,
        TransactionId $fact,
        array $awaiting,
        Money $claimed,
        Money $commanded,
        Instant $movedAt,
        ?string $causation = null,
        ?AdvanceReturnKind $kind = null,
        ?Money $undone = null,
        ?EndingReason $reason = null,
    ): self {
        return new self(
            Some($advance),
            Some($fact),
            $awaiting,
            [],
            Some($claimed),
            Some($commanded),
            Some($movedAt),
            Option::from($causation),
            Option::from($kind),
            Option::from($undone),
            Option::from($reason),
        );
    }

    /**
     * Fold one Allocation fact into the movement for `$allocation`, and settle that movement
     * once its whole offer is accounted for. A stream this saga is not waiting on changes
     * nothing.
     *
     * @param non-empty-string $allocation
     * @param callable(PendingMovement): PendingMovement $accounting
     */
    public function account(string $allocation, callable $accounting): self
    {
        $movement = $this->awaiting[$allocation] ?? null;

        if ($movement === null) {
            return $this;
        }

        $accounted = $accounting($movement);

        if (!$accounted->isAccounted()) {
            return $this->with([...$this->awaiting, $allocation => $accounted], $this->settled);
        }

        return $this->with(Dict\filter_keys($this->awaiting, static fn(string $key): bool => $key !== $allocation), [
            ...$this->settled,
            $allocation => $accounted,
        ]);
    }

    /** True once the saga's fact has been handled and its commands are out. */
    public function isStarted(): bool
    {
        return $this->advance->isSome();
    }

    /** True once the fact has been handled and every stream has accounted for what it was sent. */
    public function isResolved(): bool
    {
        return $this->isStarted() && $this->awaiting === [];
    }

    /**
     * The movement outstanding on one stream, if any.
     *
     * @param non-empty-string $allocation
     *
     * @return Option<PendingMovement>
     */
    public function awaiting(string $allocation): Option
    {
        return Option::from($this->awaiting[$allocation] ?? null);
    }

    /**
     * The orders whose streams actually accounted for the movement, never merely the orders
     * the fact named.
     *
     * @return list<OrderId>
     */
    public function accountedOrders(): array
    {
        return Vec\map(Vec\values($this->settled), static fn(PendingMovement $movement): OrderId => $movement->order);
    }

    /**
     * @param array<non-empty-string, PendingMovement> $awaiting
     * @param array<non-empty-string, PendingMovement> $settled
     */
    private function with(array $awaiting, array $settled): self
    {
        return new self(
            $this->advance,
            $this->fact,
            $awaiting,
            $settled,
            $this->claimed,
            $this->commanded,
            $this->movedAt,
            $this->causation,
            $this->kind,
            $this->undone,
            $this->reason,
        );
    }
}
