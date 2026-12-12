<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * The complete precondition for each command on a Payment attempt.
 *
 * Each method answers one question: may this command run against the payment as
 * it stands? It returns if so, and throws a `DomainException` saying why not if it
 * may not. It composes the narrower {@see PaymentProviderPolicy},
 * {@see PaymentAmountPolicy} and {@see PaymentLifecycle} rules, so an aggregate's
 * command method is one check followed by the event it records. Always call the
 * check before recording anything: a refusal must leave the aggregate untouched.
 *
 * Redelivery is not handled here. Skipping a gateway event id the payment has
 * already seen is control flow over the aggregate's own record of event ids, not a
 * refusal, so it stays on the aggregate and records nothing rather than throwing.
 */
final class PaymentPolicy
{
    public static function assertCanRequireAction(
        Provider $expected,
        Provider $actual,
        MethodFamily $family,
        PaymentState $state,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        self::assertCanTransition($family, $state, PaymentState::RequiresAction, 'require action on');
    }

    public static function assertCanAuthorize(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        MethodFamily $family,
        PaymentState $state,
        Money $authorizedAmount,
        AuthorizationTerms $terms,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($authorizedAmount, $paymentAmount);
        // The ceiling is the authorized amount plus the allowance, so a foreign allowance would
        // otherwise surface as a brick MoneyMismatchException from inside the arithmetic instead
        // of a domain refusal at the boundary.
        PaymentAmountPolicy::assertSameCurrency($terms->overcaptureAllowance, $paymentAmount);
        self::assertCanTransition($family, $state, PaymentState::Authorized, 'authorize');
        PaymentAmountPolicy::assertPositive($authorizedAmount, 'An authorization amount');
    }

    public static function assertCanRequestCapture(
        Money $paymentAmount,
        PaymentState $state,
        Money $capturedTotal,
        Money $captureCeiling,
        bool $holdSurvivesPartialCapture,
        Money $amount,
    ): void {
        PaymentAmountPolicy::assertSameCurrency($amount, $paymentAmount);

        if (!PaymentLifecycle::canRequestCapture($state)) {
            throw new DomainException('A capture can only be requested against an authorized payment.');
        }

        // Gated here as well as on the capture itself: recording an instruction that can never be
        // fulfilled would leave history implying a capture is pending when none can happen.
        self::assertTheHoldIsStillDrawable($state, $holdSurvivesPartialCapture);
        PaymentAmountPolicy::assertWithinCeiling($capturedTotal, $amount, $captureCeiling);
    }

    public static function assertCanCapture(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        MethodFamily $family,
        PaymentState $state,
        Money $capturedTotal,
        Money $captureCeiling,
        bool $holdSurvivesPartialCapture,
        Money $amount,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($amount, $paymentAmount);
        self::assertCanTransition($family, $state, PaymentState::Captured, 'capture');
        self::assertTheHoldIsStillDrawable($state, $holdSurvivesPartialCapture);
        PaymentAmountPolicy::assertWithinCeiling($capturedTotal, $amount, $captureCeiling);
    }

    public static function assertCanSubmit(
        Provider $expected,
        Provider $actual,
        MethodFamily $family,
        PaymentState $state,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        self::assertCanTransition($family, $state, PaymentState::Submitted, 'submit');
    }

    public static function assertCanConfirm(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        MethodFamily $family,
        PaymentState $state,
        Money $capturedTotal,
        Money $captureCeiling,
        Money $amount,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($amount, $paymentAmount);
        self::assertCanTransition($family, $state, PaymentState::Confirmed, 'confirm');
        PaymentAmountPolicy::assertWithinCeiling($capturedTotal, $amount, $captureCeiling);
    }

    public static function assertCanFail(
        Provider $expected,
        Provider $actual,
        MethodFamily $family,
        PaymentState $state,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        self::assertCanTransition($family, $state, PaymentState::Failed, 'fail');
    }

    public static function assertCanVoid(
        Provider $expected,
        Provider $actual,
        MethodFamily $family,
        PaymentState $state,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        self::assertCanTransition($family, $state, PaymentState::Voided, 'void');
    }

    public static function assertCanExpireAuthorization(MethodFamily $family, PaymentState $state): void
    {
        self::assertCanTransition($family, $state, PaymentState::AuthorizationExpired, 'expire the authorization of');
    }

    /**
     * Raise a live hold. Incremental authorization is how a hotel, a car hire or a fuel stop
     * grows an estimate it placed before knowing the total.
     *
     * It needs a hold that is still there: in a single-capture programme the first capture
     * released it, so there is nothing left to raise and a further charge is a fresh attempt.
     *
     * Nothing bounds the increment against the payment's face amount, deliberately: an
     * authorization may already exceed it (that is what an estimate is), and `assertCanAuthorize`
     * does not bound the original either.
     */
    public static function assertCanIncrementAuthorization(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        PaymentState $state,
        bool $holdSurvivesPartialCapture,
        Money $additionalAmount,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($additionalAmount, $paymentAmount);

        if (!PaymentLifecycle::holdIsDrawable($state, $holdSurvivesPartialCapture)) {
            throw new DomainException('An authorization can only be incremented while its hold is still drawable.');
        }

        PaymentAmountPolicy::assertPositive($additionalAmount, 'An incremental authorization');
    }

    /**
     * Give back part of a hold without ending the attempt.
     *
     * Distinct from a void, which releases the whole hold and makes the attempt terminal. A
     * partial reversal releases only undrawn head-room — the classic case being the residual
     * after a partial capture, where the money captured stands and the rest is handed back to the
     * cardholder's available balance. The attempt stays exactly where it was.
     */
    public static function assertCanReverseAuthorization(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        PaymentState $state,
        bool $holdSurvivesPartialCapture,
        Money $capturedTotal,
        Money $authorizedAmount,
        Money $amount,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($amount, $paymentAmount);

        if (!PaymentLifecycle::holdIsDrawable($state, $holdSurvivesPartialCapture)) {
            throw new DomainException('An authorization can only be reversed while its hold is still drawable.');
        }

        PaymentAmountPolicy::assertWithinUndrawnHold($capturedTotal, $amount, $authorizedAmount);
    }

    public static function assertCanDispute(
        Provider $expected,
        Provider $actual,
        Money $paymentAmount,
        MethodFamily $family,
        PaymentState $state,
        Money $capturedTotal,
        Money $amount,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);
        PaymentAmountPolicy::assertSameCurrency($amount, $paymentAmount);
        self::assertCanTransition($family, $state, PaymentState::Disputed, 'dispute');
        PaymentAmountPolicy::assertDisputeWithinSettled($amount, $capturedTotal);
    }

    public static function assertCanResolveDispute(PaymentState $state): void
    {
        if (!PaymentLifecycle::canResolveDispute($state)) {
            throw new DomainException('Only a disputed payment can have its dispute resolved.');
        }
    }

    /**
     * A dispute fee is chargeable once — and only once — a dispute has been raised, and
     * stays chargeable after the dispute ends. That is not laxity: the scheme charges the
     * fee whether the merchant wins or loses, and acquirers commonly debit it at resolution
     * rather than at the claim, so gating it on the payment still being `Disputed` would
     * refuse the ordinary case. It can therefore arrive against a restored
     * `Captured`/`Confirmed` attempt or a terminal `DisputeLost` one, which is why this asks
     * whether the attempt has *ever* been disputed rather than reading its state.
     *
     * More than one fee may land for one payment — an escalated case is charged again at
     * each stage — so nothing here bounds the count. Each is its own gateway fact with its
     * own event id, and the ledger accumulates them.
     *
     * The fee currency is not required to match the payment's. A scheme fee is levied in the
     * merchant's settlement currency, which need not be the presentment currency of the
     * charge; a same-currency guard would refuse a legitimate fact for a cross-currency
     * charge, and the journal entry balances per currency anyway.
     */
    public static function assertDisputeFeeCanBeCharged(
        Provider $expected,
        Provider $actual,
        bool $hasBeenDisputed,
        Money $fee,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);

        if (!$hasBeenDisputed) {
            throw new DomainException('A dispute fee can only be charged once a dispute has been raised.');
        }

        PaymentAmountPolicy::assertPositive($fee, 'A dispute fee');
    }

    /**
     * A stored credential belongs to a card attempt, and a recurring attempt cannot do without
     * one.
     *
     * `Recurring` means "part of a stored-credential series", so the scheme context must be
     * there. Without it a merchant-initiated transaction cannot identify itself as one, and the
     * scheme declines it or strips the liability shift. Its lifecycle is the same as `Instant`'s:
     * a recurring charge really is instant-shaped, and the schemes draw no other difference.
     *
     * The mandate family is refused a credential rather than tolerated with one. A direct debit
     * has a scheme mandate, not a card-on-file credential; carrying the value there would put
     * inert data on a permanent event shape.
     */
    public static function assertStoredCredentialFitsTheFamily(MethodFamily $family, bool $hasStoredCredential): void
    {
        if ($family === MethodFamily::Recurring && !$hasStoredCredential) {
            throw new DomainException(
                'A recurring attempt must carry a stored credential: a merchant-initiated transaction '
                . 'that cannot identify itself as one is declined by the scheme.',
            );
        }

        if (!$hasStoredCredential) {
            return;
        }

        if ($family === MethodFamily::Mandate) {
            throw new DomainException(
                "Only a card attempt carries a stored credential; the {$family->value} family has none.",
            );
        }
    }

    /**
     * The network's id for this transaction, issued by the scheme and learned from the gateway.
     *
     * Recorded on the payment because every later merchant-initiated charge against the same
     * credential has to reference the initial transaction. Issued once and never replaced: a
     * second value would silently re-point every future merchant-initiated charge at a different
     * transaction. Only card attempts are issued one.
     *
     * It is not tied to any particular state, because recording it moves no state and it can
     * arrive before any outcome is known: an `Instant` attempt may be issued the id while still
     * `Initiated`. It is refused once the attempt {@see PaymentLifecycle::hasEnded()}, because
     * those are exactly the states with nothing for a future charge to chain to: a declined,
     * voided or expired attempt never became a transaction the scheme will honour as an
     * original, and a lost dispute reverses the one that did.
     */
    public static function assertNetworkTransactionCanBeRecorded(
        Provider $expected,
        Provider $actual,
        MethodFamily $family,
        PaymentState $state,
        bool $alreadyHeld,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);

        if ($family === MethodFamily::Mandate) {
            throw new DomainException(
                "Only a card attempt is issued a network transaction reference; the {$family->value} "
                . 'family has none.',
            );
        }

        if (PaymentLifecycle::hasEnded($state)) {
            throw new DomainException(
                "Cannot record a network transaction reference against a payment in the {$state->value} state.",
            );
        }

        if ($alreadyHeld) {
            throw new DomainException(
                'A network transaction reference is already held; it is issued once and never changes.',
            );
        }
    }

    /**
     * Attaching a mandate reference is not a state transition, so it is allowed in any state
     * until the attempt {@see PaymentLifecycle::hasEnded()}; after that there is nothing left for
     * a mandate to authorize. Only one mandate is held at a time: revoke the current one before
     * attaching another.
     */
    public static function assertMandateCanBeAttached(
        Provider $expected,
        Provider $actual,
        PaymentState $state,
        bool $hasMandate,
    ): void {
        PaymentProviderPolicy::assertSameProvider($expected, $actual);

        if (PaymentLifecycle::hasEnded($state)) {
            throw new DomainException("Cannot attach a mandate reference to a payment in the {$state->value} state.");
        }

        if ($hasMandate) {
            throw new DomainException('A mandate reference is already held; revoke it before attaching another.');
        }
    }

    public static function assertMandateCanBeRevoked(bool $hasMandate): void
    {
        if (!$hasMandate) {
            throw new DomainException('No mandate reference is held, so none can be revoked.');
        }
    }

    /**
     * A further draw on a hold the first capture already released.
     *
     * Kept apart from the ceiling guard on purpose: an amount inside the ceiling can still be
     * uncapturable, because in most card programmes a partial capture releases the residual hold.
     * Collapsing the two into "exceeds the authorized amount" would misreport the reason and send
     * an integrator looking at the wrong number, when what they need is a new authorization.
     *
     * Narrower than {@see PaymentLifecycle::holdIsDrawable()}, which an increment and a
     * reversal use: those need a hold to *exist*, while a capture only needs one not to
     * have been spent. An instant charge captures straight from `Initiated` and never places a
     * hold at all, so the drawable predicate would refuse it outright.
     */
    private static function assertTheHoldIsStillDrawable(PaymentState $state, bool $holdSurvivesPartialCapture): void
    {
        if ($state === PaymentState::Captured && !$holdSurvivesPartialCapture) {
            throw new DomainException(
                'The unused authorization hold was released by the first capture, so a further capture '
                . 'needs a new authorization rather than a second draw on it.',
            );
        }
    }

    private static function assertCanTransition(
        MethodFamily $family,
        PaymentState $from,
        PaymentState $to,
        string $verb,
    ): void {
        if (!PaymentLifecycle::canTransition($family, $from, $to)) {
            throw new DomainException("Cannot {$verb} a payment in the {$from->value} state.");
        }
    }
}
