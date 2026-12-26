<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * A concrete disagreement between a lender statement and the ledger. It is never
 * silently resolved. Which fields are present is fixed by the
 * {@see LenderStatementDiscrepancyKind}: a line-level kind names the resource, the
 * statement-level net mismatch names none, and an unmatched line has no ledger
 * figure to set beside.
 */
final readonly class LenderStatementDiscrepancy
{
    /**
     * @param Option<ExternalRef> $reference
     * @param Option<Money> $against
     */
    private function __construct(
        public LenderStatementDiscrepancyKind $kind,
        public Option $reference,
        public Money $stated,
        public Option $against,
    ) {}

    /** A statement line whose reference matches no known Transaction. */
    public static function unmatchedLine(LenderStatementLine $line): self
    {
        return new self(LenderStatementDiscrepancyKind::UnmatchedLine, Some($line->reference), $line->amount, None());
    }

    /**
     * A statement line whose reference a known Transaction carries, but which states a
     * different amount than the ledger recorded, so it is not matched. Both figures
     * travel with the fact.
     */
    public static function amountMismatch(LenderStatementLine $line, Money $ledger): self
    {
        if ($line->amount->getCurrency()->getCurrencyCode() !== $ledger->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('An amount mismatch must compare amounts in one currency.');
        }

        if ($line->amount->isEqualTo($ledger)) {
            throw new InvalidArgumentException(
                'An amount mismatch requires the statement and ledger figures to differ.',
            );
        }

        return new self(
            LenderStatementDiscrepancyKind::AmountMismatch,
            Some($line->reference),
            $line->amount,
            Some($ledger),
        );
    }

    /** The statement declared a net that its own lines do not add up to. */
    public static function netMismatch(Money $net, Money $linesTotal): self
    {
        if ($net->getCurrency()->getCurrencyCode() !== $linesTotal->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('A net mismatch must compare amounts in one currency.');
        }

        if ($net->isEqualTo($linesTotal)) {
            throw new InvalidArgumentException('A net mismatch requires the net and the lines total to differ.');
        }

        return new self(LenderStatementDiscrepancyKind::NetMismatch, None(), $net, Some($linesTotal));
    }

    /**
     * Field-by-field equality, kind included. Unlike a type whose kinds populate
     * disjoint field sets, an amount mismatch and a net mismatch can differ only by
     * their reference, so the kind is compared explicitly.
     */
    public function equals(self $other): bool
    {
        return (
            $other->kind === $this->kind
            && self::sameReference($this->reference, $other->reference)
            && $other->stated->isEqualTo($this->stated)
            && self::sameAmount($this->against, $other->against)
        );
    }

    /**
     * @param Option<ExternalRef> $ours
     * @param Option<ExternalRef> $theirs
     */
    private static function sameReference(Option $ours, Option $theirs): bool
    {
        return $ours->mapOrElse(
            static fn(): bool => $theirs->isNone(),
            static fn(ExternalRef $reference): bool => $theirs->isSomeAnd(
                static fn(ExternalRef $other): bool => $other->equals($reference),
            ),
        );
    }

    /**
     * @param Option<Money> $ours
     * @param Option<Money> $theirs
     */
    private static function sameAmount(Option $ours, Option $theirs): bool
    {
        return $ours->mapOrElse(
            static fn(): bool => $theirs->isNone(),
            static fn(Money $money): bool => $theirs->isSomeAnd(
                static fn(Money $other): bool => $other->isEqualTo($money),
            ),
        );
    }
}
