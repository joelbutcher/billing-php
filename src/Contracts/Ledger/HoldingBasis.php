<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * The basis on which the business holds a sum of money, which decides the kind of
 * bank account it must sit in.
 *
 * A business collecting money for others is often required to keep it apart from
 * its own. Money it holds for its customers belongs in a customer-money account;
 * money it collects as a principal's agent, on terms under which it is the
 * principal's once collected, belongs in a principal-money account, apart from
 * customers' money; and only what is due to the business itself
 * belongs in its operating account. One business may hold different sums on
 * different bases, so the basis is resolved per {@see Transaction} by a
 * {@see HoldingBasisRouting}, not fixed on the chart.
 *
 * Which basis applies to which money is a legal question about the business's
 * agreements, not a software one. Configure the routing from that answer. Where a
 * principal has agreed that money collected as its agent stays the customer's until
 * it is paid onward, hold it on {@see self::Customers}.
 */
enum HoldingBasis
{
    /** Money held for customers, in a customer-money account. */
    case Customers;

    /**
     * Money collected as a principal's agent, on terms under which it is the
     * principal's once collected, in a principal-money account.
     */
    case Principal;

    /** The business's own money, in its operating account. */
    case Own;
}
