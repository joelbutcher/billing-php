<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Dict;
use Psl\Vec;

/**
 * A balanced double-entry posting: the lines it moves, when, and the
 * {@see JournalSource} it was posted for.
 *
 * Build one with {@see self::of()}, which refuses an entry that does not balance
 * per currency. Entries are never amended; correct one by recording
 * {@see self::reversedAs()} under a new source.
 */
final readonly class JournalEntry
{
    /**
     * @param VectorInterface<JournalLine> $lines always the immutable copy {@see of()} took and
     *                                            balanced, never the caller's vector
     */
    private function __construct(
        public JournalSource $source,
        public Instant $occurredAt,
        public VectorInterface $lines,
    ) {}

    /**
     * Balance the lines and keep a private, immutable copy of them.
     *
     * The copy is what makes the balance check mean anything. `$lines` may be a
     * `MutableVector` the caller still holds, and storing that reference would let
     * a line appended *after* the check land in an entry already proven to
     * balance — an unbalanced posting that no later guard looks for, because
     * everything downstream trusts the entry. So the lines are copied first and
     * the copy is what gets checked and kept: the caller's vector can change
     * afterwards without the entry noticing.
     *
     * @param VectorInterface<JournalLine> $lines
     *
     * @throws UnbalancedJournalEntry when the lines do not balance to zero per currency
     */
    public static function of(JournalSource $source, Instant $occurredAt, VectorInterface $lines): self
    {
        $lines = new Vector($lines->toArray());

        if ($lines->count() === 0) {
            throw UnbalancedJournalEntry::empty();
        }

        /** @var array<string, Money> $debits */
        $debits = [];
        /** @var array<string, Money> $credits */
        $credits = [];

        foreach ($lines as $line) {
            $currency = $line->amount->getCurrency()->getCurrencyCode();

            if ($line->isDebit()) {
                $debits[$currency] = ($debits[$currency] ?? Money::zero($currency))->plus($line->amount);

                continue;
            }

            $credits[$currency] = ($credits[$currency] ?? Money::zero($currency))->plus($line->amount);
        }

        foreach (Vec\keys(Dict\merge($debits, $credits)) as $currency) {
            $debited = $debits[$currency] ?? Money::zero($currency);
            $credited = $credits[$currency] ?? Money::zero($currency);

            if (!$debited->isEqualTo($credited)) {
                throw UnbalancedJournalEntry::forCurrency($currency, $debited->minus($credited));
            }
        }

        return new self($source, $occurredAt, $lines);
    }

    /**
     * The same posting the other way round, under a new source and a new
     * timestamp.
     *
     * This is how the ledger corrects itself, and the only way it can: an entry
     * is recorded once per source and never amended, so a mis-posting, a
     * period-end accrual or a reversed allocation is undone by *adding* the
     * opposite entry, leaving both facts and the date each was decided in the
     * stream. Deleting or editing the original would destroy the audit trail
     * that is the whole point of keeping one.
     *
     * The reversal balances by construction — flipping every side preserves the
     * per-currency totals — but is still built through {@see of()}, so the
     * invariant is checked rather than assumed.
     *
     * @throws \LogicException when handed the source it is reversing (programmer error)
     */
    public function reversedAs(JournalSource $source, Instant $occurredAt): self
    {
        if ($source->equals($this->source)) {
            throw new \LogicException('A reversing entry must carry its own source, not the source it reverses.');
        }

        $reversed = [];

        foreach ($this->lines as $line) {
            $reversed[] = $line->isDebit()
                ? JournalLine::credit($line->account, $line->amount)
                : JournalLine::debit($line->account, $line->amount);
        }

        return self::of($source, $occurredAt, new Vector($reversed));
    }
}
