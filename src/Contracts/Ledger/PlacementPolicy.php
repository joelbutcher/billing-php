<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use Superscript\Monads\Option\Option;

/**
 * Maps an order placement onto the journal entry that records it.
 *
 * It takes {@see OrderTotals} rather than a single amount because the two sides
 * of a placement are recognised differently: the net is income (whenever the
 * implementation decides income is earned) while the tax is a liability owed
 * from the moment of supply, and no implementation is free to defer it. Posting
 * the whole gross to revenue would overstate income by the tax.
 *
 * ## What a placement entry does not cover: `billing.order.netted_to_credit`
 *
 * A corrective document that nets below zero is placed at a zero amount due, and
 * the gross owed back to the customer travels on the `billing.order.netted_to_credit`
 * event that follows `billing.order.placed`. **Nothing in the core consumes that event.**
 * Wiring only this policy therefore leaves a silent gap: no customer-credit
 * liability is booked.
 *
 * Where the tax goes depends on the document, and the events say which:
 *
 * - ordinarily the placement carries no tax codes, so this policy answers `None`
 *   and the per-code tax rides on the credit's `taxes`, unrelieved until the
 *   credit is disposed of;
 * - when the credit would otherwise relieve more tax than it is worth (a taxed
 *   credit outweighing an exempt charge in tax but not in value), the placement
 *   keeps the codes and this policy posts the relief itself —
 *   `Dr tax_liability:{code} / Cr {recognition}` — and the credit's `taxes` is
 *   empty.
 *
 * Either way, every code is on exactly one of the two events, never both.
 *
 * A consumer that places corrective documents must react to
 * `billing.order.netted_to_credit` and dispose of the credit. Booked as a CustomerBalance
 * credit under `CreditSource::CreditNote`, its ledger fact comes from
 * {@see \JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory},
 * which carries the event's `taxes` onto the transaction. The default posting
 * policy then books the whole of it in one entry:
 *
 *     Dr credit_notes                   the event's net of tax
 *     Dr tax_liability:{code}           each positive code (a negative one — a charge
 *                                       line's tax the credit outweighed — is credited)
 *       Cr customer_balance:{residency} the gross
 *
 * A credit-note transaction built by hand without the event's `taxes` posts
 * the gross against `credit_notes` and overstates `tax_liability:{code}` by
 * exactly those taxes. This policy is not widened to post the excess itself
 * because the excess's destination — which customer-balance residency, or a
 * refund, or nothing — is the consumer's disposal decision, and booking it here
 * as well as on that disposal would book it twice.
 */
interface PlacementPolicy
{
    /**
     * Answers `None` when the placement moved nothing that can be posted.
     *
     * A fully-offset corrective document — a charge and a signed credit line
     * that cancel exactly — owes nothing, earns nothing and collects no
     * tax. `JournalLine` amounts are strictly positive and `JournalEntry::of()`
     * refuses an empty entry, so there is no entry that could represent it.
     * That absence is an expected outcome rather than a failure, so it is a
     * value in the signature: the order is still placed and `billing.order.placed`
     * still carries its totals, and only the journal has nothing to say.
     *
     * @return Option<JournalEntry>
     */
    public function postPlacement(
        JournalSource $source,
        Instant $occurredAt,
        OrderTotals $totals,
        ChartOfAccounts $accounts,
    ): Option;
}
