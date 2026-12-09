<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * A {@see TransactionType} that undoes some of a taxable supply — a refund, a
 * refund onto stored balance, a credit note — and so may carry the per-code tax
 * inside its amount ({@see Transaction::$taxes}) for the posting to relieve.
 *
 * Output tax was credited to `tax_liability:{code}` when the supply was placed.
 * Undo part of the supply and part of that liability goes with it, so the
 * reversal debits the income side for its net and `tax_liability:{code}` for
 * the tax, against the destination for the gross. Posting the whole gross
 * against income instead leaves the relieved tax sitting in the liability:
 * overstated tax owed, understated net income.
 *
 * It is a capability, not a flag, for the same reason the gateway ports are:
 * the transaction types that may carry tax say so by implementing it or its
 * counterpart {@see RecordsSupply}, and a {@see Transaction} refuses a breakdown
 * on any type that implements neither. A bad debt
 * ({@see TransactionTypes\WriteOff}) or a goodwill gesture
 * ({@see TransactionTypes\GoodwillCredit}) does not reduce the supply — its tax
 * stays owed — so neither implements this, and handing either one a breakdown
 * is a programmer error rather than a tax line silently dropped.
 *
 * **Its posted debit is the income it reverses.** That is what reversing a
 * supply means, and it is the side the default posting policy splits the tax
 * out of. A type running the other way, adding to a supply rather than undoing
 * it, implements {@see RecordsSupply} instead.
 *
 * Not a wire identifier: nothing about it is serialized. A transaction's tax
 * breakdown is, under its own key.
 */
interface ReversesSupply extends TransactionType {}
