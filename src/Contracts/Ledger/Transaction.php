<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Ledger\Contracts\LedgerAggregateRoot;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\Transaction as LedgerTransaction;
use JoelButcher\Ledger\Contracts\TransactionId;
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
 *
 * It implements the ledger's {@see LedgerTransaction} with one-line accessors
 * over its public properties, and is stored by
 * {@see \JoelButcher\Billing\Core\Ledger\BillingTransactionCodec} in the shape
 * billing has always stored.
 */
final readonly class Transaction implements LedgerTransaction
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
            if ($tax->amount->getCurrency()->getCurrencyCode() !== $money->getCurrency()->getCurrencyCode()) {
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

    public function id(): TransactionId
    {
        return $this->id;
    }

    public function type(): TransactionType
    {
        return $this->type;
    }

    public function money(): Money
    {
        return $this->money;
    }

    public function occurredAt(): Instant
    {
        return $this->occurredAt;
    }

    /**
     * What each side of a faithful posting of the fact moves: its amount, plus
     * every code of tax it still owes. The ledger requires a transaction-backed
     * entry to move exactly twice this.
     *
     * Without a breakdown that is the amount — the gross pair every untaxed fact
     * posts. A positive code changes nothing: its tax is debited out of the
     * liability *instead of* the income side, inside the same gross. A negative
     * code — a charge line's output tax the credit outweighed, which
     * {@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy} puts on the
     * credit — is tax the fact *raises*. Journal lines are strictly positive and
     * direction is the side, so raising it is a credit to `tax_liability:{code}`
     * beside the gross credited to the destination, and the income side's debit
     * grows by the same amount to balance it. Either side then moves the gross
     * plus that owed tax, and requiring only the gross would refuse the one
     * honest posting of such a fact.
     *
     * This is the total the fact implies, not the posting policy's choice of
     * accounts: it cannot tell a flat posting of an all-positive breakdown from
     * the split one, because both move the gross on each side.
     */
    public function amountPerSide(): Money
    {
        $perSide = $this->money;

        foreach ($this->taxes as $tax) {
            if (!$tax->amount->isNegative()) {
                continue;
            }

            $perSide = $perSide->minus($tax->amount);
        }

        return $perSide;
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
