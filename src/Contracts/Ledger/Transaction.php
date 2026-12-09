<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Psl\Iter;

/**
 * A confirmed money movement for the ledger to record: its {@see $type}, how
 * much, which gateway or lender it moved through ({@see $externalRef}) and which
 * context produced it ({@see $provenance}).
 *
 * A transaction is a fact, not a request: build one once the money has moved,
 * post it with a {@see PostingPolicy} and record both through
 * {@see LedgerAggregateRoot::recordTransaction()}. The amount is always positive;
 * the type says which way it runs.
 */
final readonly class Transaction
{
    /** @var list<TaxTotal> */
    public array $taxes;

    /**
     * @param list<TaxTotal> $taxes the tax inside {@see $money}, one entry per code. Only a type that
     *                              {@see ReversesSupply} or {@see RecordsSupply} may carry one; empty means
     *                              the gross posts whole. On a reversal a code is signed as on
     *                              `billing.order.netted_to_credit`: positive is tax the fact relieves, negative is
     *                              tax it still owes. On a charge every code is the tax it raises, so none
     *                              may be negative.
     *
     * @throws InvalidArgumentException when the amount is not positive, or the breakdown is on a type that
     *     neither records nor reverses a supply, is in another currency, names a code twice, raises negative
     *     tax on a charge or exceeds the amount (programmer error)
     */
    public function __construct(
        public TransactionId $id,
        public TransactionType $type,
        public Money $money,
        public ExternalRef $externalRef,
        public Provenance $provenance,
        public Instant $occurredAt,
        array $taxes = [],
    ) {
        if (!$money->isPositive()) {
            throw new InvalidArgumentException('A transaction amount must be strictly positive.');
        }

        if ($taxes !== [] && !$type instanceof ReversesSupply && !$type instanceof RecordsSupply) {
            throw new InvalidArgumentException(
                "A {$type->wireName()} transaction cannot carry tax: only a type that records or reverses a "
                . 'supply raises or relieves any.',
            );
        }

        $codes = [];

        foreach ($taxes as $tax) {
            if (!$tax->amount->getCurrency()->is($money->getCurrency())) {
                throw new InvalidArgumentException('A transaction\'s tax must be in the transaction\'s currency.');
            }

            // One tax line per code is posted, so a code named twice is a breakdown
            // that was never aggregated — the same refusal OrderTotals makes.
            if (Iter\contains($codes, $tax->code)) {
                throw new InvalidArgumentException(
                    "Tax code {$tax->code} appears twice on one transaction; a breakdown is totalled by code.",
                );
            }

            // A charge raises its tax; tax it would owe back is a reversal of its own.
            if ($type instanceof RecordsSupply && $tax->amount->isNegative()) {
                throw new InvalidArgumentException(
                    "A {$type->wireName()} transaction cannot carry negative tax under {$tax->code}: "
                    . 'a charge raises tax and never relieves any.',
                );
            }

            $codes[] = $tax->code;
        }

        $this->taxes = $taxes;

        // The tax is *inside* the amount, so it can be all of it (a credit that is
        // pure tax relief) but never more: the income side would post a negative net.
        if ($this->netOfTax()->isNegative()) {
            throw new InvalidArgumentException(
                "A transaction's tax ({$this->taxTotal()}) cannot exceed its amount ({$money}).",
            );
        }
    }

    /**
     * Every code's tax, summed and signed: what this fact relieves or raises
     * overall. Zero when there is no breakdown.
     */
    public function taxTotal(): Money
    {
        $total = Money::zero($this->money->getCurrency(), $this->money->getContext());

        foreach ($this->taxes as $tax) {
            $total = $total->plus($tax->amount);
        }

        return $total;
    }

    /**
     * The amount less its tax: what the fact moves through the income side. The
     * whole amount when there is no breakdown, so an untaxed fact posts exactly its
     * amount.
     */
    public function netOfTax(): Money
    {
        return $this->money->minus($this->taxTotal());
    }

    /**
     * Facts are identified by their id: two references to the same recorded fact
     * are equal regardless of any other field.
     */
    public function equals(self $other): bool
    {
        return $other->id->equals($this->id);
    }
}
