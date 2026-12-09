<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Psl\Collection\VectorInterface;

/**
 * Money a lender paid the business for one or more orders, and the money that moves
 * between the business and that lender because of it.
 *
 * An advance has no lifecycle. It is the record of lender-stated money facts: the
 * advance itself, the commission the lender pays, commission it takes back, and money
 * that goes back to the lender as a clawback or a refund. Whatever agreement,
 * approval, cooling-off or recourse terms sit behind those facts are yours; the advance
 * records the amounts you report and refuses any that its running totals cannot hold.
 *
 * Every amount is the lender's figure, which you record as given: the core never derives
 * a commission, a clawback or the tax inside a refund. Each one must be positive, in the
 * advance's currency, and carry a reference whose provider is the advance's lender, so it
 * can only ever post to that lender's `lender_clearing` account. A refused call throws a
 * `DomainException` before anything is recorded.
 *
 * Two running totals bound what can be recorded. Commission taken back can never exceed
 * the commission recorded, and the clawbacks and refunds together can never
 * exceed the advance. Each fact yields one ledger {@see Transaction}, which
 * {@see self::producedTransactions()} returns.
 *
 * @extends AggregateRoot<LenderAdvanceId>
 */
interface LenderAdvanceAggregateRoot extends AggregateRoot
{
    /**
     * Record the commission the lender pays for this advance, yielding a `commission`
     * {@see Transaction} for `$amount`.
     */
    public function recordCommission(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $commission,
        Instant $recordedAt,
    ): void;

    /**
     * Record commission the lender takes back, for example when the customer settles
     * early, yielding a `commission_clawback` {@see Transaction}. Refused when the total
     * taken back would exceed the commission recorded. It moves no money for the orders.
     */
    public function recordCommissionClawback(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $clawback,
        Instant $recordedAt,
    ): void;

    /**
     * Record that the lender took back part of the advance while the sale stands, for
     * example under recourse after a default, yielding a `clawback` {@see Transaction}.
     * Refused when the total given back would exceed the advance.
     */
    public function recordClawback(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $clawback,
        Instant $recordedAt,
    ): void;

    /**
     * Record that the sale the lender paid for, or part of it, was undone and `$gross`
     * goes back to the lender rather than to the customer, yielding a `refund_to_lender`
     * {@see Transaction}. `$taxes` is the tax inside `$gross`, one entry per code, which
     * the posting relieves; it is yours to state and the core never works it out. Refused
     * when the total given back would exceed the advance.
     *
     * @param list<TaxTotal> $taxes
     */
    public function refundToLender(
        TransactionId $transactionId,
        Money $gross,
        array $taxes,
        ExternalRef $refund,
        Instant $refundedAt,
    ): void;

    /**
     * The ledger facts this advance has produced, in the order they were recorded.
     *
     * @return VectorInterface<Transaction>
     */
    public function producedTransactions(): VectorInterface;
}
