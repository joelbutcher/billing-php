<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

/**
 * A customer's credit on account, one stream per customer, with an independent
 * sub-balance per currency.
 *
 * It keeps two compartments. The internal balance is held by the core, which is
 * authoritative for it: {@see self::credit()}, {@see self::debit()} and
 * {@see self::applyToOrder()} move it. The gateway mirror tracks credit a provider
 * holds on the customer's behalf: {@see self::pushGatewayCredit()} raises it,
 * {@see self::ingestGatewayApplication()} lowers it, and
 * {@see self::reconcileMirror()} checks it against what the provider reports.
 *
 * The balance never goes negative and never caps: applying £100 of a £60 balance is
 * refused, not applied as £60, because moving a different amount than the caller
 * asked for would leave whatever planned around the request under-funded.
 *
 * @extends AggregateRoot<CustomerBalanceId>
 */
interface CustomerBalanceAggregateRoot extends AggregateRoot
{
    /**
     * Credit money to the internal balance in the amount's currency. A card top-up
     * credited with {@see CreditOrigin::prepaymentFor()} naming its charge is what a
     * later {@see self::requestWithdrawal()} can pay back.
     *
     * It takes a {@see CreditOrigin} rather than a bare {@see CreditSource} because
     * a refund credit must name the refund it settles: the cumulative-refund cap
     * lives on the Refund aggregate, and a credit that names no refund has passed
     * no cap.
     *
     * Crediting the same refund twice is a no-op, and so is crediting the same top-up
     * capture twice (a prepayment naming the same payment and gateway event), so a
     * redelivered message cannot hand the customer a second copy. Credits that name
     * neither, such as goodwill or a prepayment without its capture, are credited each
     * time.
     *
     * While the balance settles shortfalls from credit ({@see self::settleShortfallsFromCredit()}),
     * the new credit pays what the customer owes in its currency in the same write, before
     * any of it is spendable: first what chargebacks left owed ({@see self::chargebackOwedIn()}), one
     * `billing.balance.chargeback_owed_settled` per recovery, oldest first; then each open claim
     * ({@see self::recordShortfall()}), one `billing.balance.applied_to_order` with
     * `settlesShortfall` per order, oldest first. The credit can pay part of one and nothing
     * of those after it; it never settles more than its own amount. A redelivered credit is
     * a no-op, so it settles nothing either.
     */
    public function credit(Money $amount, CreditOrigin $origin): void;

    /**
     * Have new credit on this balance pay what the customer owes before it can be spent
     * anywhere else (see {@see self::credit()}). Only credit that arrives afterwards settles
     * anything, never more than its own amount; each payment is a spend, so which part of the
     * balance stays card cash follows {@see \JoelButcher\Billing\Core\CustomerBalance\BalanceCash}
     * (other credit first). Records `billing.balance.shortfall_settlement_enabled`; a no-op when already on.
     *
     * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} records a claim for an
     * order the balance cannot cover only while this is on, so tell it through
     * {@see \JoelButcher\Billing\Contracts\Process\AvailableBalance::$settlesShortfalls}.
     */
    public function settleShortfallsFromCredit(): void;

    /**
     * Make new credit spendable at once again. Open claims stay open, settled by nothing,
     * until their orders release them. Records `billing.balance.shortfall_settlement_disabled`; a
     * no-op when already off.
     */
    public function stopSettlingShortfallsFromCredit(): void;

    /** Whether new credit settles what is owed before it is spendable. */
    public function settlesShortfallsFromCredit(): bool;

    /**
     * Draw on the balance for an order that settles shortfalls from credit: claim the whole
     * `$amount` the order has left to fund, and pay what the balance holds towards it at once,
     * in the same write. Records `billing.balance.shortfall_recorded`, then pays what the balance holds
     * in that currency in the order new credit would: what chargebacks left owed, then older
     * open claims, oldest first, and this claim last, as `billing.balance.applied_to_order` with
     * `settlesShortfall` (its first settlement is named `shortfall:{order id}:1`). What is left
     * is paid by later credit, claims oldest first.
     *
     * Because the draw and the claim are one write, decided from what the balance holds then,
     * no credit can land between them and nothing is left unclaimed: two orders planned on the
     * same credit each claim what the other left.
     *
     * A claim is an instruction to settle the order's receivable from credit, not the
     * receivable itself, which the ledger holds. The balance itself never goes negative. A
     * balance that opted in to settling shortfalls and has no limit recorded holds claims
     * without limit, and that is what such a balance means from then on. A future limit on
     * the total the balance is responsible for settling may refuse a claim that would exceed
     * it; that refusal is reserved as `billing.balance.shortfall_refused`, so build the saga's caller
     * not to assume every claim is recorded. Only settlements come
     * off a claim; credit you apply to the order by hand does not, so the order's saga
     * releases the claim when it sees one.
     *
     * A balance that does not settle shortfalls from credit still answers, because
     * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} waits for
     * `billing.balance.shortfall_recorded` before it can finish, and it may have read the balance just
     * before you opted out. It records the claim, draws what it holds for this order alone,
     * and releases the claim (`billing.balance.shortfall_released`) in the same write, so no later
     * credit is held for it.
     *
     * One claim per order: recording again for an order already claimed, even one since
     * released, records nothing, which is what makes a redelivered command safe. A
     * non-positive amount throws. Leave recording claims to the saga.
     */
    public function recordShortfall(OrderId $orderId, Money $amount): void;

    /**
     * Close an order's claim for the `$reason` given: the order was paid some other way, other
     * money reached it, or it is final. A claim is an instruction to settle the order's
     * receivable from credit, so releasing it closes the instruction and leaves the receivable,
     * which the ledger holds, as it was. To give the receivable up, write the claim off with
     * {@see self::writeOffShortfall()} instead.
     *
     * A claim recorded and not yet closed is always answered with
     * `billing.balance.shortfall_released`, carrying the reason, what was still outstanding (zero when
     * credit had already settled it all) and everything it was settled by, so whoever asked
     * always hears back. The order's saga closes the claim only once it has seen settlements worth that
     * much, since a settlement recorded before the release can reach it after. Releasing a
     * claim already released, or an order with no claim, records nothing.
     *
     * Releasing by hand is fine, but stamp the fact with the order's correlation (see
     * {@see \JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator}) so
     * the order's saga sees it.
     */
    public function releaseShortfall(OrderId $orderId, ShortfallReleaseReason $reason): void;

    /**
     * Close an order's open claim because you gave up the receivable it was settling. Records
     * `billing.balance.shortfall_written_off` with what the claim still had outstanding, what credit
     * had settled of it, and `$reference`, the write-off you hold it under. No later credit
     * settles it.
     *
     * It posts nothing: the loss is on the order's receivable, so post a `write_off` against
     * the order in the ledger. The order's saga treats the write-off as the claim's closure,
     * which is how a claim held open past an expiry the order refused comes to an end.
     *
     * Writing off again under the same reference records nothing, so a redelivered command is
     * safe. An order with no open claim with something outstanding, including one already
     * released or written off under another reference, throws a `DomainException`; an empty
     * reference an `InvalidArgumentException`. Stamp the fact with the order's correlation, as
     * for a release by hand.
     *
     * @param string $reference the write-off the receivable is given up under; never empty
     */
    public function writeOffShortfall(OrderId $orderId, string $reference): void;

    /**
     * What is still outstanding on an order's claim, or none when it has no open claim.
     *
     * @return Option<Money>
     */
    public function shortfallOutstandingFor(OrderId $orderId): Option;

    /**
     * Debit the internal balance for a reason other than funding an order, such as
     * expiring it under your own policy. Use {@see self::applyToOrder()} to fund an
     * order, and {@see self::requestWithdrawal()} to pay credit back to the customer.
     * Overdrawing throws.
     */
    public function debit(Money $amount): void;

    /**
     * Debit the internal balance to settle a charge your own billing system raised,
     * when the core does not hold the order behind it. `$charge` is that system's
     * reference for the charge.
     *
     * An insufficient balance is an expected outcome, so it comes back as an `Err`
     * and nothing is recorded; the balance is never capped. Debiting a charge already
     * debited for the same amount records nothing and answers `Ok` again, so a
     * redelivered usage event cannot take the money twice. The same charge with a
     * different amount throws.
     *
     * Save the balance before acting on the answer, so a charge is never marked paid
     * by a debit that failed to persist:
     *
     * ```php
     * $debit = $balance->debitFor($charge, Money::of('4.00', 'GBP'));
     * $balances->persist($balance);
     * $debit->match(
     *     err: fn(BalanceRejection $rejection) => $this->collectElsewhere($charge, $rejection),
     *     ok: fn(Money $debited) => $this->markSettled($charge),
     * );
     * ```
     *
     * A redelivery answers `Ok` too, so marking the charge settled must be safe to
     * repeat. Post the ledger from the recorded `billing.balance.debited` fact, never from
     * the `Ok`: a redelivery records no fact, so it posts nothing.
     *
     * @return Result<Money, BalanceRejection> the debited amount on success, including on a redelivery
     */
    public function debitFor(ExternalRef $charge, Money $amount): Result;

    /**
     * Apply internal balance to an order. The resulting `billing.balance.applied_to_order`
     * is a funding fact, which {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess}
     * offers to the order's allocation.
     *
     * An insufficient balance is an expected outcome, not a programmer error, so it
     * comes back as an `Err` and nothing is recorded:
     *
     * ```php
     * $balance->applyToOrder($orderId, Money::of('42.00', 'GBP'), $effect->key->value)->match(
     *     err: fn(BalanceRejection $rejection) => $this->fundElsewhere($orderId, $rejection),
     *     ok: fn(Money $applied) => null,
     * );
     * ```
     *
     * `$application` names this application so a redelivery can be recognised. For a draw
     * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} commands, pass the
     * effect's {@see \JoelButcher\Billing\Contracts\Process\EffectKey} value; for one you
     * make yourself, pass the id of the message that asked for it. Applying under an identity
     * already applied records nothing and answers `Ok` with the amount first applied, even if
     * this call asked for a different amount or the balance has since been spent, so the
     * consumer moves on rather than wedging. A rejected application records nothing, so its
     * identity stays free. The same identity for a different order is not a redelivery but a
     * reused identity, so it throws rather than reporting that order funded. Without an
     * identity every call applies, so one order can be funded by several applications. An
     * empty identity throws.
     *
     * @param string|null $application the identity of this application, if it has one; never empty
     *
     * @return Result<Money, BalanceRejection> the applied amount on success, or the amount first applied on a redelivery
     */
    public function applyToOrder(OrderId $orderId, Money $amount, ?string $application = null): Result;

    /**
     * Reverse an earlier application to an order, restoring the credit, for example
     * when the allocation it funded is undone on a refund or chargeback. History is
     * not rewritten; a compensating fact is recorded.
     *
     * Throws if the amount exceeds what was applied to that order in that currency.
     */
    public function reverseApplication(OrderId $orderId, Money $amount): void;

    /**
     * Record credit pushed to a provider-held balance for `$customer`, raising the
     * gateway mirror. It carries a {@see CreditOrigin} so a refund pushed there
     * has to name the refund that authorised it.
     *
     * A push is recorded once per refund and once per top-up capture, as
     * {@see self::credit()} is, so a redelivered message cannot raise the mirror twice.
     * The record cannot undo a second push you already made to the provider, so pass the
     * same refund or capture to the provider as its idempotency key. Pushes that name
     * neither are recorded each time. A push and an internal credit keep separate
     * records, so the same capture can do one of each.
     */
    public function pushGatewayCredit(Money $amount, CreditOrigin $origin, ExternalRef $customer): void;

    /**
     * Record that the provider applied held credit to an invoice on its own,
     * lowering the gateway mirror.
     *
     * The provider is authoritative for this money, so the fact is always recorded,
     * even when it exceeds the mirror. In that case the mirror is clamped at zero
     * and a `billing.balance.mirror_discrepancy_detected` fact is recorded alongside it.
     * The method is idempotent on `$gatewayEventId`: a redelivered webhook records
     * nothing.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function ingestGatewayApplication(Money $amount, ExternalRef $invoice, string $gatewayEventId): void;

    /**
     * Compare the balance a provider reports with the mirror in that currency and
     * record a `billing.balance.mirror_discrepancy_detected` fact if they differ. The mirror
     * itself is not corrected; deciding what to do about the difference is yours.
     */
    public function reconcileMirror(Money $gatewayBalance): void;

    /**
     * Recover a top-up's chargeback from the internal balance the top-up funded.
     *
     * The scheme has already taken the money, so the claim is recorded in full and
     * never refused for want of balance. The balance gives up as much of it as the card
     * cash it holds covers, and the rest is recorded as owed by the customer
     * ({@see self::chargebackOwedIn()}). Credit you granted (goodwill, a credit note, a
     * refund to balance) is never taken back, as it is never withdrawn; a top-up counts as
     * card cash only when it was credited naming its charge. The balance never goes
     * negative. Both halves are on the one `billing.balance.chargeback_recovered` fact.
     *
     * Idempotent on the payment and dispute: a redelivered recovery records nothing.
     * A non-positive claim throws.
     *
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function recoverChargeback(PaymentId $payment, string $dispute, Money $claim): void;

    /**
     * Undo a chargeback recovery because the dispute was won: what was recovered goes
     * back onto the internal balance, together with whatever later credit paid towards what
     * was owed, and what is still owed is cleared. Without such payments, that is exactly
     * what the recovery recorded.
     *
     * Idempotent: restoring a recovery already restored records nothing. Restoring a
     * recovery this balance never recorded throws.
     *
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function restoreChargebackRecovery(PaymentId $payment, string $dispute): void;

    /**
     * Record that the customer paid `$amount` of what a chargeback recovery left owed some way
     * other than this balance, such as an invoice they settled. {@see self::chargebackOwedIn()} drops by
     * that much, withdrawals are no longer held back for it, and no later credit settles it
     * again. Record it before opting a balance in to settling shortfalls, for any debt you have
     * already collected, or the next credit collects it a second time.
     *
     * `$reference` is the invoice or receipt you hold the payment under. Recording the same
     * amount again under the same reference for the same recovery records nothing, so a
     * redelivered command is safe; a different amount under it throws a `DomainException`, and
     * a second payment needs its own reference.
     *
     * If the dispute is won afterwards, the restoration names this amount as `paid_elsewhere`
     * for you to give back the way you took it. More than the recovery still has owed in the
     * amount's currency, a non-positive amount, or a recovery this balance never recorded
     * throws a `DomainException`, and an empty reference an `InvalidArgumentException`; none
     * records anything.
     *
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param string $reference the invoice or receipt the payment is held under; never empty
     */
    public function recordOwedPaidElsewhere(
        PaymentId $payment,
        string $dispute,
        Money $amount,
        string $reference,
    ): void;

    /**
     * Give up `$amount` of what a chargeback recovery left owed as uncollectable. It clears the
     * debt exactly as {@see self::recordOwedPaidElsewhere()} does, and refuses the same things,
     * but the customer never paid it: post it with
     * {@see \JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory::forOwedWriteOff()},
     * and if the dispute is won afterwards the restoration names it as `written_off`, with
     * nothing to give back.
     *
     * `$reference` is the write-off you hold it under. Writing off the same amount again under
     * the same reference for the same recovery records nothing; a different amount under it
     * throws a `DomainException`.
     *
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param string $reference the write-off the debt is given up under; never empty
     */
    public function writeOffOwed(PaymentId $payment, string $dispute, Money $amount, string $reference): void;

    /**
     * Everything this balance is settling for the customer in a currency:
     * {@see self::chargebackOwedIn()} plus {@see self::claimsOutstandingIn()}. It is kept apart
     * from the available credit, which never goes negative. There is no double count: the
     * balance holds only what each claim still has to settle, never the order's receivable,
     * which the ledger holds. Withdrawals are refused while it is above zero.
     */
    public function owedIn(Currency $currency): Money;

    /**
     * What the customer owes in a currency for top-up chargebacks the balance could not cover,
     * or zero. This is a debt the balance itself carries; the ledger carries it in
     * `accounts_receivable`.
     */
    public function chargebackOwedIn(Currency $currency): Money;

    /**
     * What open claims still have to settle in a currency, or zero: the part of each order's
     * receivable this balance has been told to settle from credit and has not yet settled.
     */
    public function claimsOutstandingIn(Currency $currency): Money;

    /**
     * The available internal credit in a currency, or zero if that sub-balance has
     * never been touched. This is what {@see self::applyToOrder()} draws on.
     */
    public function internalAvailableIn(Currency $currency): Money;

    /**
     * The gateway mirror in a currency, or zero if nothing has been mirrored. This
     * is what {@see self::reconcileMirror()} compares against.
     */
    public function gatewayMirrorIn(Currency $currency): Money;

    /**
     * Ask to pay unused balance back to the card that topped it up. The money is
     * reserved at once, so it cannot be spent while the refund is in flight, and
     * nothing is posted to the ledger until the gateway confirms it.
     *
     * `$topUpCharge` is the gateway charge the refund is taken against, and each
     * withdrawal names one top-up charge. It must be a charge this balance was credited
     * from with {@see CreditOrigin::prepaymentFor()}, naming that charge, in the
     * amount's currency; anything else answers `Err(charge_not_a_top_up)`, because
     * refunding it would send this balance to a card that never paid into it.
     * `$refundability` is that charge's position from its refunds; leave this
     * balance's withdrawals out of its already-refunded total, because the balance
     * adds every open or paid withdrawal it holds against the same charge itself.
     *
     * Only card cash can be withdrawn. More than the balance holds answers
     * `Err(insufficient_balance)`. More than the top-up funded, less its chargebacks
     * and this balance's withdrawals against it, or more than the card cash still on
     * the balance, answers `Err(exceeds_top_up)`: goodwill and other credit stay to be
     * spent. Spending draws on that other credit before cash. More than the charge can
     * still refund answers `Err(exceeds_refundable)`. Whichever it is, nothing is
     * reserved; a withdrawal is never capped. Requesting again with the
     * same id and the same amount and charge reserves nothing more and answers `Ok`
     * while the withdrawal is open or paid. After it failed the money is released, so
     * the same request answers `Err(withdrawal_already_failed)`: retry under a new
     * withdrawal id. The same id for a different request throws.
     *
     * When you see `billing.balance.withdrawal_requested`, ask the gateway to refund the
     * charge, then record its answer with {@see self::submitWithdrawal()} or
     * {@see self::failWithdrawal()}.
     *
     * @return Result<Money, BalanceRejection> the reserved amount, including on a redelivery
     */
    public function requestWithdrawal(
        WithdrawalId $withdrawal,
        Money $amount,
        ExternalRef $topUpCharge,
        ChargeRefundability $refundability,
    ): Result;

    /**
     * Record that the gateway accepted the withdrawal's refund. Its reference is how
     * the outcome webhook finds this withdrawal again. An acknowledgement from a
     * different provider than the top-up charge's throws, as does one for a
     * withdrawal that is not waiting for the gateway.
     */
    public function submitWithdrawal(WithdrawalId $withdrawal, GatewayAck $ack): void;

    /**
     * Record that the gateway confirmed the refund. The reserved money is gone and
     * {@see self::producedWithdrawalTransaction()} now returns the `balance_payout`
     * to post. Only a submitted withdrawal can be paid. A confirmation after a
     * recorded failure throws: the money has gone back to the customer twice, and
     * that needs a person, not a rule.
     */
    public function markWithdrawalPaid(WithdrawalId $withdrawal, Instant $paidAt): void;

    /**
     * Record that the gateway declined the refund, straight away or by webhook. The
     * reserved money is spendable again and nothing is posted. A paid or already
     * failed withdrawal cannot fail.
     *
     * **Record only a decline the provider has confirmed.** A timeout or other
     * `retryable` error may have reached the provider and still refund the card, so
     * leave the withdrawal where it is, find out what happened, and record that.
     */
    public function failWithdrawal(WithdrawalId $withdrawal, GatewayError $error, Instant $failedAt): void;

    /**
     * Where the withdrawal has got to, or none for an id never requested on this
     * balance.
     *
     * @return Option<WithdrawalState>
     */
    public function withdrawalState(WithdrawalId $withdrawal): Option;

    /**
     * The `balance_payout` a paid withdrawal posts, recorded under an id derived from
     * the balance and the withdrawal so it can only ever be posted once. None until the withdrawal is
     * paid.
     *
     * @return Option<Transaction>
     */
    public function producedWithdrawalTransaction(WithdrawalId $withdrawal): Option;
}
