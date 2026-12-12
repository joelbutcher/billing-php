<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * A {@see TransactionType} that adds to a taxable supply, such as an additional
 * charge on a sale already made, and so may carry the per-code output tax inside
 * its amount ({@see Transaction::$taxes}) for the posting to raise.
 *
 * It is the counterpart of {@see ReversesSupply}. A sale placed through an order
 * credits its output tax to `tax_liability:{code}` in the placement entry. A charge
 * raised on its own, outside an order, needs the same split: the customer owes the
 * gross, the business earns the net, and the tax is owed onward. Posting the whole
 * gross to income instead understates tax owed and overstates net income.
 *
 * **Its posted credit is the income it records.** That is the side the default
 * posting policy splits the tax out of. Every code it carries is zero or positive:
 * a charge raises tax and never relieves any, so a negative code is refused when
 * the {@see Transaction} is built.
 *
 * Tax is a fact you supply, never one the core derives. Work it out with the rate
 * that applies to the supply and hand it in, as you do for an order's lines.
 *
 * Not a wire identifier: nothing about it is serialized. A transaction's tax
 * breakdown is, under its own key.
 */
interface RecordsSupply extends TransactionType {}
