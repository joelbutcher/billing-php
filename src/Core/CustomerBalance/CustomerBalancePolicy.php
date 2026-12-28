<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceHolding;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use Psl\Str;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * The preconditions for the commands on a customer balance. Each method returns if
 * the command may run and throws a `DomainException` if not, so the aggregate can
 * check before it records anything.
 *
 * An insufficient balance is an expected outcome, not a precondition: applying to
 * an order and {@see self::chargeDebit()} return it as a {@see BalanceRejection}.
 */
final class CustomerBalancePolicy
{
    private const string SHORTFALL_SETTLEMENT_PREFIX = 'shortfall:';

    public static function assertCanCredit(Money $amount): void
    {
        BalanceMovement::assertPositiveMovement($amount, 'A credit amount must be strictly positive.');
    }

    public static function assertCanDebit(BalanceHolding $internal, Money $amount): void
    {
        if (!$internal->covers($amount)) {
            throw new DomainException('A debit cannot overdraw the available internal balance in that currency.');
        }
    }

    /**
     * Whether a debit for a charge should be recorded.
     *
     * A charge already debited for the same amount answers `Ok(false)`: the request
     * is a redelivery and nothing more is taken, even if the balance has since been
     * spent. Asking for more than the balance holds answers `Err`, because the
     * customer running short is an expected outcome. A different amount or currency
     * for a charge already debited is a programmer error and throws.
     *
     * @param Money|null $alreadyDebited what this charge was debited for before, if it was
     *
     * @return Result<bool, BalanceRejection> `Ok(true)` to record the debit, `Ok(false)` to record nothing
     *
     * @throws DomainException when the amount is not strictly positive, or the charge was already debited for another amount
     */
    public static function chargeDebit(BalanceHolding $internal, ?Money $alreadyDebited, Money $amount): Result
    {
        BalanceMovement::assertPositiveMovement($amount, 'A charge debit must be strictly positive.');

        if ($alreadyDebited !== null) {
            if (
                $alreadyDebited->getCurrency()->getCurrencyCode() !== $amount->getCurrency()->getCurrencyCode()
                || !$alreadyDebited->isEqualTo($amount)
            ) {
                throw new DomainException(
                    "This charge was already debited for {$alreadyDebited}; it cannot be debited for {$amount}.",
                );
            }

            return Ok(false);
        }

        if (!$internal->covers($amount)) {
            return Err(BalanceRejection::insufficientBalance());
        }

        return Ok(true);
    }

    /**
     * What a balance has reserved or paid out against one top-up charge, in one
     * currency: every withdrawal on that charge that has not failed. A failed
     * withdrawal released its money, so it no longer counts.
     *
     * @param iterable<array{WithdrawalRequest, WithdrawalState}> $withdrawals
     */
    public static function withdrawnFromCharge(ExternalRef $charge, Currency $currency, iterable $withdrawals): Money
    {
        $total = Money::zero($currency);

        foreach ($withdrawals as [$request, $state]) {
            if (
                $state === WithdrawalState::Failed
                || !$request->charge->equals($charge)
                || $request->amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()
            ) {
                continue;
            }

            $total = $total->plus($request->amount);
        }

        return $total;
    }

    /**
     * How a chargeback claim on one payment comes off the top-up charges that payment
     * funded on this balance, given in the order they were first credited.
     *
     * One payment can be captured more than once, so the claim is taken from each
     * charge in turn, up to what that charge still has after earlier chargebacks. Any
     * claim beyond all of them lands on the last charge, so the whole claim is always
     * accounted for. A charge the claim does not reach is left out of the answer.
     *
     * @param array<string, TopUpFunding> $topUps charge key => what it funded
     *
     * @return array<string, Money> charge key => the part of the claim it takes
     */
    public static function chargebackAcrossTopUps(array $topUps, Money $claim): array
    {
        $spread = [];
        $left = $claim;
        $last = null;

        foreach ($topUps as $key => $topUp) {
            $last = $key;
            $room = $topUp->withdrawable(Money::zero($claim->getCurrency()));
            $taken = $room->isGreaterThan($left) ? $left : $room;
            $left = $left->minus($taken);

            if ($taken->isPositive()) {
                $spread[$key] = $taken;
            }
        }

        if ($last !== null && $left->isPositive()) {
            $spread[$last] = ($spread[$last] ?? Money::zero($claim->getCurrency()))->plus($left);
        }

        return $spread;
    }

    /**
     * Decide a request to pay unused balance back through the gateway.
     *
     * Answers `Ok(true)` when the withdrawal should be recorded and `Ok(false)` when
     * `$previous`, the request already recorded under the same id, is this same
     * request delivered again while it is open or paid. The same request after it
     * failed answers `Err(withdrawal_already_failed)`: the failure released the money,
     * so answering `Ok` would report a reservation that does not exist.
     *
     * A new request is checked in this order, and the first failure is the answer:
     *
     * - `$topUp` is the cash the named charge put on this balance in the amount's
     *   currency, or `null` when it put none there. A charge that did not top this
     *   balance up answers `Err(charge_not_a_top_up)`: refunding it would send money to
     *   a card that never paid it in.
     * - `$owed`, everything the balance is still settling for the customer in that
     *   currency (chargeback debt and open claims), must be zero, or `Err(owed_outstanding)`.
     *   Cash does not leave while the balance is settling what the customer owes.
     * - The balance must cover the amount, or `Err(insufficient_balance)`.
     * - The amount, with `$alreadyWithdrawnFromCharge` (this balance's open and paid
     *   withdrawals against the same charge), must fit inside what the top-up funded,
     *   and the amount must fit inside `$cashOnBalance`, the card cash the balance still
     *   holds (see {@see BalanceCash}). Otherwise `Err(exceeds_top_up)`. This is what
     *   keeps goodwill and other non-cash credit from being paid out to a card, including
     *   credit that arrived after the top-up's own cash was spent.
     * - The charge must still be able to refund the same total, or `Err(exceeds_refundable)`.
     *
     * None of them is ever capped.
     *
     * @return Result<bool, BalanceRejection>
     *
     * @throws DomainException when the amount is not positive, or the id was already used for a different request
     */
    public static function withdrawal(
        BalanceHolding $internal,
        ?WithdrawalRequest $previous,
        ?WithdrawalState $previousState,
        WithdrawalRequest $request,
        ChargeRefundability $refundability,
        ?TopUpFunding $topUp,
        Money $alreadyWithdrawnFromCharge,
        Money $cashOnBalance,
        Money $owed,
    ): Result {
        BalanceMovement::assertPositiveMovement($request->amount, 'A withdrawal must be strictly positive.');

        if ($previous !== null) {
            if (!$previous->isSameAs($request)) {
                throw new DomainException(
                    "This withdrawal was already requested for {$previous->describe()}; "
                    . "it cannot be requested for {$request->describe()}.",
                );
            }

            return $previousState === WithdrawalState::Failed
                ? Err(BalanceRejection::withdrawalAlreadyFailed())
                : Ok(false);
        }

        if ($topUp === null) {
            return Err(BalanceRejection::chargeNotATopUp());
        }

        if ($owed->isPositive()) {
            return Err(BalanceRejection::owedOutstanding());
        }

        if (!$internal->covers($request->amount)) {
            return Err(BalanceRejection::insufficientBalance());
        }

        if (
            $topUp->withdrawable($alreadyWithdrawnFromCharge)->isLessThan($request->amount)
            || $cashOnBalance->isLessThan($request->amount)
        ) {
            return Err(BalanceRejection::exceedsTopUp());
        }

        if (!$refundability->permits($request->amount->plus($alreadyWithdrawnFromCharge))) {
            return Err(BalanceRejection::exceedsRefundable());
        }

        return Ok(true);
    }

    public static function assertReversalAllowed(?Money $appliedInCurrency, Money $amount): void
    {
        if ($appliedInCurrency === null) {
            throw new DomainException(
                'A reversal cannot exceed the amount previously applied to the order in that currency.',
            );
        }

        BalanceMovement::assertReversible($amount, $appliedInCurrency);
    }

    /**
     * The identity an application to an order is named by, so a redelivery can be
     * recognised, or `null` when it names nothing. An empty identity could never be told
     * apart from another, so it is a programmer error. So is an identity in the `shortfall:`
     * namespace, which the balance keeps for the payments it makes towards a claim (see
     * {@see self::shortfallSettlement()}): taking one would let a hand application pass for a
     * settlement, or a settlement for a redelivery of it.
     *
     * @return non-empty-string|null
     *
     * @throws InvalidArgumentException when the identity is empty
     * @throws DomainException when the identity is in the reserved `shortfall:` namespace
     */
    public static function namedApplication(?string $application): ?string
    {
        if ($application === '') {
            throw new InvalidArgumentException('An application must be named by a non-empty identity.');
        }

        if ($application !== null && Str\starts_with($application, self::SHORTFALL_SETTLEMENT_PREFIX)) {
            throw new DomainException(
                "The \"shortfall:\" prefix is reserved for the payments a balance makes towards a claim; \"{$application}\" cannot name an application you make.",
            );
        }

        return $application;
    }

    public static function assertCanPushGatewayCredit(Money $amount): void
    {
        BalanceMovement::assertPositiveMovement($amount, 'A gateway credit amount must be strictly positive.');
    }

    public static function assertCanIngestGatewayApplication(Money $amount): void
    {
        BalanceMovement::assertPositiveMovement($amount, 'A gateway application amount must be strictly positive.');
    }

    public static function assertCanRecoverChargeback(Money $claim): void
    {
        BalanceMovement::assertPositiveMovement($claim, 'A chargeback claim must be strictly positive.');
    }

    /**
     * How much of a chargeback claim the internal balance can give up: all of it when the
     * card cash the balance holds covers it, otherwise all of that cash.
     *
     * Bounded by cash, not by everything the balance holds, for the same reason a withdrawal
     * is: goodwill, a credit note or a refund to balance is credit you granted, not money the
     * customer paid in, so a chargeback never takes it back. The rest of the claim is
     * recorded as owed by the customer.
     *
     * This splits the claim rather than capping it. The scheme has already taken the
     * money, so the claim is not a request the caller could resize, and refusing it
     * would leave the loss recorded against nobody. Whatever this does not return is
     * recorded beside it as owed by the customer, so the two halves always add up to
     * the whole claim and the balance never goes negative.
     *
     * @param Money $cash the card cash the balance holds, never more than {@see BalanceHolding::$available}
     */
    public static function recoverable(BalanceHolding $internal, Money $cash, Money $claim): Money
    {
        return Money::min($claim, $cash, $internal->available);
    }

    /**
     * The restoration of a recovery whose dispute was won. What the balance gave up comes
     * back, and so does whatever later credit paid towards the outstanding half
     * (`$settledSince`). What the customer paid outside the balance (`$paidElsewhere`) is named
     * for you to give back, and what you wrote off (`$writtenOff`) is named apart from it,
     * because the customer never paid it and nothing goes back. The rest of the outstanding
     * half is no longer owed. The four still add up to the whole claim.
     */
    public static function restorationOf(
        BalanceChargebackRecovered $recovery,
        Money $settledSince,
        Money $paidElsewhere,
        Money $writtenOff,
    ): BalanceChargebackRecoveryRestored {
        return new BalanceChargebackRecoveryRestored(
            $recovery->payment,
            $recovery->dispute,
            $recovery->recovered->plus($settledSince),
            $recovery->outstanding->minus($settledSince)->minus($paidElsewhere)->minus($writtenOff),
            $paidElsewhere,
            $writtenOff,
        );
    }

    /**
     * Debt a recovery left owed can be cleared outside the balance, paid or written off, only
     * up to what is still owed on it: more would have the balance believe the customer
     * overpaid a debt it cannot pay back.
     *
     * @param Money $stillOwed what the recovery still has owed
     *
     * @throws DomainException when the amount is not positive, or more than is still owed
     */
    public static function assertCanClearOwed(Money $stillOwed, Money $amount): void
    {
        BalanceMovement::assertPositiveMovement($amount, 'Debt cleared outside the balance must be strictly positive.');

        if ($amount->isGreaterThan($stillOwed)) {
            throw new DomainException(
                "Cannot clear {$amount} of debt outside the balance: more than the {$stillOwed} still owed.",
            );
        }
    }

    /**
     * Whether clearing `$amount` under a reference already used for the same recovery
     * (`$recorded`, what it cleared then, or null when the reference is new) is a redelivery
     * of that clearance, and so records nothing. Only the exact same amount is: a different
     * amount under the same reference is a different fact misnamed, and is refused rather than
     * dropped.
     *
     * @throws DomainException when the reference already cleared a different amount
     */
    public static function isClearanceRedelivery(?Money $recorded, Money $amount, string $reference): bool
    {
        if ($recorded === null) {
            return false;
        }

        if (
            $recorded->getCurrency()->getCurrencyCode() !== $amount->getCurrency()->getCurrencyCode()
            || !$recorded->isEqualTo($amount)
        ) {
            throw new DomainException(
                "Reference {$reference} already cleared {$recorded} of this debt, so it cannot clear {$amount}.",
            );
        }

        return true;
    }

    /**
     * A write-off closes an open claim, so there must be one: an order this balance never
     * claimed for, or a claim already released or written off under another reference, has
     * nothing left to write off.
     */
    public static function refuseShortfallWriteOff(OrderId $orderId): never
    {
        throw new DomainException("Order {$orderId->value} has no open claim on this balance to write off.");
    }

    /**
     * The reference debt cleared outside the balance is held under: the invoice or receipt it
     * was paid on, or the write-off that gave it up. It is what tells a redelivery from a
     * second payment of the same amount, so an empty one is a programmer error.
     *
     * @return non-empty-string
     *
     * @throws InvalidArgumentException when the reference is empty
     */
    public static function clearanceReference(string $reference): string
    {
        if ($reference === '') {
            throw new InvalidArgumentException(
                'Debt cleared outside the balance must name the reference it is held under.',
            );
        }

        return $reference;
    }

    /**
     * The identity the `$settlement`th payment towards an order's claim is applied under:
     * `shortfall:{order id}:{n}`, counting from 1. Each claim belongs to one order, and each
     * credit that pays towards it is the next payment, so two credits paying one claim are
     * named apart, and the order is always part of the name.
     *
     * The identity is stored on `billing.balance.applied_to_order`, so its shape is permanent.
     *
     * @param positive-int $settlement
     *
     * @return non-empty-string
     */
    public static function shortfallSettlement(OrderId $order, int $settlement): string
    {
        return self::SHORTFALL_SETTLEMENT_PREFIX . "{$order->value}:{$settlement}";
    }

    public static function assertCanRecordShortfall(Money $amount): void
    {
        BalanceMovement::assertPositiveMovement($amount, 'A shortfall must be strictly positive.');
    }

    /**
     * How `$credit` pays what is owed: chargeback debt first, then claims for orders the
     * balance could not cover, each list in the order given (oldest first). Each entry takes
     * as much as is left, so the credit can pay part of one entry and nothing of those after
     * it. `$credit` is a new credit, before any of it is spendable, or what the balance holds
     * when a new claim draws on it; either way the newest claim is paid last.
     *
     * Debt goes first because the scheme has already taken that money and nothing else in
     * the core collects it, and because a customer in debt cannot withdraw; an unpaid
     * order still has its payment window and other ways to be paid.
     *
     * @template TDebt of array-key
     * @template TClaim of array-key
     *
     * @param array<TDebt, Money> $debts what each chargeback recovery still has owed
     * @param array<TClaim, Money> $claims what each order's claim still has outstanding
     *
     * @return array{debts: array<TDebt, Money>, claims: array<TClaim, Money>} only the entries the credit reaches, with what it pays each
     */
    public static function settleFromCredit(Money $credit, array $debts, array $claims): array
    {
        [$paidDebts, $left] = self::payInTurn($credit, $debts);
        [$paidClaims] = self::payInTurn($left, $claims);

        return ['debts' => $paidDebts, 'claims' => $paidClaims];
    }

    /**
     * @template TKey of array-key
     *
     * @param array<TKey, Money> $owed
     *
     * @return array{array<TKey, Money>, Money}
     */
    private static function payInTurn(Money $left, array $owed): array
    {
        $paid = [];

        foreach ($owed as $key => $outstanding) {
            $taken = Money::min($left, $outstanding);

            if ($taken->isPositive()) {
                $paid[$key] = $taken;
                $left = $left->minus($taken);
            }
        }

        return [$paid, $left];
    }

    /**
     * A restoration undoes a recovery the balance recorded, so restoring one it never
     * recorded means the caller has the wrong balance or the wrong dispute.
     */
    public static function assertRecovered(?BalanceChargebackRecovered $recovery): BalanceChargebackRecovered
    {
        return $recovery ?? throw new DomainException(
            'No chargeback recovery is recorded on this balance for that payment and dispute.',
        );
    }
}
