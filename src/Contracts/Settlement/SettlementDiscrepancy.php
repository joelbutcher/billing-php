<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * A concrete disagreement between a settlement report and the ledger — the audit
 * fact behind `billing.settlement.discrepancy_detected`. Never silently resolved: an
 * unmatched line carries the FULL line (so no report line is ever dropped), an
 * amount mismatch carries the line and the ledger {@see Transaction} it disagrees
 * with, an unsettled transaction carries the ledger fact nobody has accounted for,
 * and a payout mismatch carries both sides of the failed reconciliation. Which
 * fields are present is fixed by the {@see SettlementDiscrepancyKind}.
 */
final readonly class SettlementDiscrepancy
{
    /**
     * @param Option<SettlementLine> $line
     * @param Option<Transaction> $transaction
     * @param Option<Money> $declared
     * @param Option<Money> $expected
     */
    private function __construct(
        public SettlementDiscrepancyKind $kind,
        public Option $line,
        public Option $transaction,
        public Option $declared,
        public Option $expected,
    ) {}

    /** A report line whose charge matches no known Transaction. */
    public static function unmatchedLine(SettlementLine $line): self
    {
        return new self(SettlementDiscrepancyKind::UnmatchedLine, Some($line), None(), None(), None());
    }

    /**
     * A report line that matched a known {@see Transaction} by reference but
     * settles a different amount. Both sides travel with the fact: the line
     * carries what the gateway reported, {@see $transaction} carries what the
     * ledger recorded — and its id, so an operator can go straight to the
     * originating payment instead of re-deriving it from the reference.
     */
    public static function amountMismatch(SettlementLine $line, Transaction $ledger): self
    {
        if ($line->settlesAmount($ledger->money)) {
            throw new InvalidArgumentException(
                'An amount mismatch requires the line gross and the ledger amount to differ.',
            );
        }

        return new self(SettlementDiscrepancyKind::AmountMismatch, Some($line), Some($ledger), None(), None());
    }

    /**
     * A Transaction the ledger is carrying unsettled past the point the consumer
     * wants it chased, which this report does not settle either. The only kind that
     * is not about anything IN the report — it is about what is missing from it.
     */
    public static function unsettledTransaction(Transaction $outstanding): self
    {
        return new self(SettlementDiscrepancyKind::UnsettledTransaction, None(), Some($outstanding), None(), None());
    }

    /** The gateway declared a payout that the report's own lines do not add up to. */
    public static function payoutMismatch(Money $declared, Money $expected): self
    {
        if ($declared->getCurrency()->getCurrencyCode() !== $expected->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('A payout mismatch must compare amounts in one currency.');
        }

        if ($declared->isEqualTo($expected)) {
            throw new InvalidArgumentException(
                'A payout mismatch requires the declared and expected amounts to differ.',
            );
        }

        return new self(SettlementDiscrepancyKind::PayoutMismatch, None(), None(), Some($declared), Some($expected));
    }

    /**
     * Field-by-field equality. Every kind populates a field set no other kind
     * can produce — a line alone, a line and a transaction, a transaction alone,
     * or the amount pair alone (fixed by the private constructor) — so comparing
     * the fields alone still decides kind equality; a separate kind guard would be
     * unreachable logic. Adding a kind means checking that property still holds.
     */
    public function equals(self $other): bool
    {
        return (
            self::sameLine($this->line, $other->line)
            && self::sameTransaction($this->transaction, $other->transaction)
            && self::sameAmount($this->declared, $other->declared)
            && self::sameAmount($this->expected, $other->expected)
        );
    }

    /**
     * @param Option<Transaction> $ours
     * @param Option<Transaction> $theirs
     */
    private static function sameTransaction(Option $ours, Option $theirs): bool
    {
        return $ours->mapOrElse(
            static fn(): bool => $theirs->isNone(),
            static fn(Transaction $transaction): bool => $theirs->isSomeAnd(
                static fn(Transaction $other): bool => $other->equals($transaction),
            ),
        );
    }

    /**
     * @param Option<SettlementLine> $ours
     * @param Option<SettlementLine> $theirs
     */
    private static function sameLine(Option $ours, Option $theirs): bool
    {
        return $ours->mapOrElse(
            static fn(): bool => $theirs->isNone(),
            static fn(SettlementLine $line): bool => $theirs->isSomeAnd(
                static fn(SettlementLine $other): bool => $other->equals($line),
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
