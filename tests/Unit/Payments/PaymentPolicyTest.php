<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\Money\Money;
use Closure;
use DomainException;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\PaymentPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaymentPolicy::class)]
final class PaymentPolicyTest extends TestCase
{
    private function stripe(): Provider
    {
        return Provider::fromString('stripe');
    }

    private function money(string $amount = '100.00', string $currency = 'GBP'): Money
    {
        return Money::of($amount, $currency);
    }

    // --- happy paths (cover the composed delegations + legal transitions) ---

    #[Test]
    public function everyCommandPreconditionPassesForAValidInvocation(): void
    {
        $gbp = $this->money();
        $zero = Money::zero('GBP');

        PaymentPolicy::assertCanRequireAction(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::AuthCapture,
            PaymentState::Initiated,
        );
        PaymentPolicy::assertCanAuthorize(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Initiated,
            $gbp,
            AuthorizationTerms::singleCapture($gbp),
        );
        PaymentPolicy::assertCanRequestCapture($gbp, PaymentState::Authorized, $zero, $gbp, false, $gbp);
        PaymentPolicy::assertCanCapture(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Authorized,
            $zero,
            $gbp,
            false,
            $gbp,
        );
        PaymentPolicy::assertCanSubmit(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::Mandate,
            PaymentState::Initiated,
        );
        PaymentPolicy::assertCanConfirm(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::Mandate,
            PaymentState::Submitted,
            $zero,
            $gbp,
            $gbp,
        );
        PaymentPolicy::assertCanFail($this->stripe(), $this->stripe(), MethodFamily::Instant, PaymentState::Initiated);
        PaymentPolicy::assertCanVoid(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::AuthCapture,
            PaymentState::Authorized,
        );
        PaymentPolicy::assertCanExpireAuthorization(MethodFamily::AuthCapture, PaymentState::Authorized);
        PaymentPolicy::assertCanIncrementAuthorization(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            PaymentState::Authorized,
            false,
            $this->money('50.00'),
        );
        PaymentPolicy::assertCanReverseAuthorization(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            PaymentState::Authorized,
            false,
            $zero,
            $gbp,
            $this->money('40.00'),
        );
        PaymentPolicy::assertCanDispute(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Captured,
            $gbp,
            $gbp,
        );
        PaymentPolicy::assertCanResolveDispute(PaymentState::Disputed);
        PaymentPolicy::assertDisputeFeeCanBeCharged($this->stripe(), $this->stripe(), true, $this->money('15.00'));
        PaymentPolicy::assertMandateCanBeAttached($this->stripe(), $this->stripe(), PaymentState::Submitted, false);
        PaymentPolicy::assertMandateCanBeRevoked(true);
        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Instant, false);
        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Instant, true);
        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::AuthCapture, true);
        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Recurring, true);
        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Mandate, false);
        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::Recurring,
            PaymentState::Initiated,
            false,
        );

        $this->expectNotToPerformAssertions();
    }

    // --- transition legality (private helper) ---

    #[Test]
    public function anIllegalTransitionThrowsWithTheVerbAndState(): void
    {
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot capture a payment in the initiated state.');

        // AuthCapture cannot go Initiated -> Captured.
        PaymentPolicy::assertCanCapture(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Initiated,
            Money::zero('GBP'),
            $gbp,
            false,
            $gbp,
        );
    }

    #[Test]
    public function anOvercaptureAllowanceInAnotherCurrencyIsRejected(): void
    {
        // The ceiling is the authorized amount plus the allowance, so a foreign allowance would
        // throw a brick MoneyMismatchException deep inside the ceiling arithmetic instead of a
        // domain refusal at the boundary.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The amount currency must match the payment currency GBP.');

        PaymentPolicy::assertCanAuthorize(
            $this->stripe(),
            $this->stripe(),
            $this->money(),
            MethodFamily::AuthCapture,
            PaymentState::Initiated,
            $this->money(),
            new AuthorizationTerms(false, Money::of('15.00', 'USD')),
        );
    }

    #[Test]
    public function aSecondCaptureIsRefusedWhenTheFirstReleasedTheHold(): void
    {
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The unused authorization hold was released by the first capture, so a further capture needs a new '
            . 'authorization rather than a second draw on it.',
        );

        // 40.00 is well inside the 100.00 ceiling; what refuses it is the released hold.
        PaymentPolicy::assertCanCapture(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Captured,
            $this->money('60.00'),
            $gbp,
            false,
            $this->money('40.00'),
        );
    }

    #[Test]
    public function aSecondCaptureIsAllowedWhenTheHoldSurvived(): void
    {
        $gbp = $this->money();

        PaymentPolicy::assertCanCapture(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Captured,
            $this->money('60.00'),
            $gbp,
            true,
            $this->money('40.00'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aFurtherCaptureCannotEvenBeRequestedAgainstAReleasedHold(): void
    {
        // Recording an instruction that can never be fulfilled would leave an audit trail
        // implying a capture is pending when none can happen.
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The unused authorization hold was released by the first capture, so a further capture needs a new '
            . 'authorization rather than a second draw on it.',
        );

        PaymentPolicy::assertCanRequestCapture(
            $gbp,
            PaymentState::Captured,
            $this->money('60.00'),
            $gbp,
            false,
            $this->money('40.00'),
        );
    }

    #[Test]
    public function anAuthorizationCannotBeIncrementedOnceTheHoldIsGone(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization can only be incremented while its hold is still drawable.');

        PaymentPolicy::assertCanIncrementAuthorization(
            $this->stripe(),
            $this->stripe(),
            $this->money(),
            PaymentState::Voided,
            false,
            $this->money('50.00'),
        );
    }

    #[Test]
    public function aNonPositiveIncrementIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An incremental authorization must be strictly positive.');

        PaymentPolicy::assertCanIncrementAuthorization(
            $this->stripe(),
            $this->stripe(),
            $this->money(),
            PaymentState::Authorized,
            false,
            Money::zero('GBP'),
        );
    }

    #[Test]
    public function anAuthorizationCannotBeReversedOnceTheHoldIsGone(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization can only be reversed while its hold is still drawable.');

        PaymentPolicy::assertCanReverseAuthorization(
            $this->stripe(),
            $this->stripe(),
            $this->money(),
            PaymentState::AuthorizationExpired,
            false,
            Money::zero('GBP'),
            $this->money(),
            $this->money('40.00'),
        );
    }

    // --- off-table state guards ---

    #[Test]
    public function captureCannotBeRequestedFromANonAuthorizedState(): void
    {
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A capture can only be requested against an authorized payment.');

        PaymentPolicy::assertCanRequestCapture($gbp, PaymentState::Initiated, Money::zero('GBP'), $gbp, false, $gbp);
    }

    #[Test]
    public function aDisputeCannotBeResolvedFromANonDisputedState(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Only a disputed payment can have its dispute resolved.');

        PaymentPolicy::assertCanResolveDispute(PaymentState::Captured);
    }

    #[Test]
    public function aDisputeFeeCannotBeChargedAgainstAPaymentThatWasNeverDisputed(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A dispute fee can only be charged once a dispute has been raised.');

        // No dispute has been raised, so there is no dispute for a fee to belong to.
        PaymentPolicy::assertDisputeFeeCanBeCharged($this->stripe(), $this->stripe(), false, $this->money('15.00'));
    }

    #[Test]
    public function aNonPositiveDisputeFeeIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A dispute fee must be strictly positive.');

        PaymentPolicy::assertDisputeFeeCanBeCharged($this->stripe(), $this->stripe(), true, Money::zero('GBP'));
    }

    #[Test]
    public function aDisputeFeeFromAnotherProviderIsRejected(): void
    {
        $this->expectException(DomainException::class);

        PaymentPolicy::assertDisputeFeeCanBeCharged(
            $this->stripe(),
            Provider::fromString('adyen'),
            true,
            $this->money('15.00'),
        );
    }

    #[Test]
    public function aRecurringAttemptWithoutAStoredCredentialIsRejected(): void
    {
        // The scheme declines a merchant-initiated transaction that cannot identify itself as
        // one, so a recurring family with no credential is a charge that will fail.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A recurring attempt must carry a stored credential: a merchant-initiated transaction that cannot '
            . 'identify itself as one is declined by the scheme.',
        );

        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Recurring, false);
    }

    #[Test]
    public function aMandateAttemptCarryingAStoredCredentialIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Only a card attempt carries a stored credential');

        PaymentPolicy::assertStoredCredentialFitsTheFamily(MethodFamily::Mandate, true);
    }

    #[Test]
    public function aNonCardAttemptIsIssuedNoNetworkTransactionReference(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Only a card attempt is issued a network transaction reference; the mandate family has none.',
        );

        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::Mandate,
            PaymentState::Initiated,
            false,
        );
    }

    #[Test]
    public function aNetworkTransactionReferenceIsIssuedOnceAndNeverReplaced(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A network transaction reference is already held');

        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::Instant,
            PaymentState::Initiated,
            true,
        );
    }

    #[Test]
    public function aNetworkTransactionReferenceFromAnotherProviderIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('a payment stream cannot mix providers');

        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->stripe(),
            Provider::fromString('adyen'),
            MethodFamily::Instant,
            PaymentState::Initiated,
            false,
        );
    }

    /** @return iterable<string, array{PaymentState}> */
    public static function endedStates(): iterable
    {
        yield 'failed' => [PaymentState::Failed];
        yield 'voided' => [PaymentState::Voided];
        yield 'authorization expired' => [PaymentState::AuthorizationExpired];
        yield 'dispute lost' => [PaymentState::DisputeLost];
    }

    #[Test]
    #[DataProvider('endedStates')]
    public function aNetworkTransactionReferenceCannotBeRecordedOnceTheAttemptHasEnded(PaymentState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            "Cannot record a network transaction reference against a payment in the {$state->value} state.",
        );

        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->stripe(),
            $this->stripe(),
            MethodFamily::Instant,
            $state,
            false,
        );
    }

    // --- mandate presence ---

    #[Test]
    public function aMandateCannotBeAttachedWhenOneIsAlreadyHeld(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A mandate reference is already held; revoke it before attaching another.');

        PaymentPolicy::assertMandateCanBeAttached($this->stripe(), $this->stripe(), PaymentState::Submitted, true);
    }

    #[Test]
    #[DataProvider('endedStates')]
    public function aMandateReferenceCannotBeAttachedOnceTheAttemptHasEnded(PaymentState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Cannot attach a mandate reference to a payment in the {$state->value} state.");

        PaymentPolicy::assertMandateCanBeAttached($this->stripe(), $this->stripe(), $state, false);
    }

    #[Test]
    public function aMandateCannotBeRevokedWhenNoneIsHeld(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No mandate reference is held, so none can be revoked.');

        PaymentPolicy::assertMandateCanBeRevoked(false);
    }

    // --- every guard of every composed precondition ---

    private const string MIXED_PROVIDERS =
        'This value belongs to provider adyen, but the payment was initiated against '
            . 'stripe; a payment stream cannot mix providers.';

    private const string FOREIGN_CURRENCY = 'The amount currency must match the payment currency GBP.';

    /**
     * One invocation per (command, guard): every argument valid except the one the guard
     * watches. Each command method is the *complete* precondition of an aggregate command, so a
     * sub-policy call dropped from one of them is a guard the aggregate no longer has — the
     * shared policies' own tests cannot see that, because the rule still exists, just not here.
     * The message pins which guard refused: several of them throw the same class, and a later
     * guard firing in place of a deleted earlier one must not pass.
     *
     * @return iterable<string, array{Closure(): void, string}>
     */
    public static function refusals(): iterable
    {
        $stripe = Provider::fromString('stripe');
        $adyen = Provider::fromString('adyen');
        $gbp = Money::of('100.00', 'GBP');
        $usd = Money::of('100.00', 'USD');
        $zero = Money::zero('GBP');
        $terms = AuthorizationTerms::singleCapture($gbp);

        yield 'require action: provider' => [
            static fn() => PaymentPolicy::assertCanRequireAction(
                $stripe,
                $adyen,
                MethodFamily::AuthCapture,
                PaymentState::Initiated,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'require action: transition' => [
            static fn() => PaymentPolicy::assertCanRequireAction(
                $stripe,
                $stripe,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
            ),
            'Cannot require action on a payment in the authorized state.',
        ];

        yield 'authorize: authorized amount currency' => [
            static fn() => PaymentPolicy::assertCanAuthorize(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Initiated,
                $usd,
                $terms,
            ),
            self::FOREIGN_CURRENCY,
        ];
        yield 'authorize: transition' => [
            static fn() => PaymentPolicy::assertCanAuthorize(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
                $gbp,
                $terms,
            ),
            'Cannot authorize a payment in the authorized state.',
        ];
        yield 'authorize: positive amount' => [
            static fn() => PaymentPolicy::assertCanAuthorize(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Initiated,
                $zero,
                $terms,
            ),
            'An authorization amount must be strictly positive.',
        ];

        yield 'request capture: currency' => [
            static fn() => PaymentPolicy::assertCanRequestCapture(
                $gbp,
                PaymentState::Authorized,
                $zero,
                $gbp,
                false,
                $usd,
            ),
            self::FOREIGN_CURRENCY,
        ];
        yield 'request capture: ceiling' => [
            static fn() => PaymentPolicy::assertCanRequestCapture(
                $gbp,
                PaymentState::Authorized,
                $zero,
                $gbp,
                false,
                Money::of('100.01', 'GBP'),
            ),
            'The cumulative captured amount cannot exceed the authorized amount.',
        ];

        yield 'capture: provider' => [
            static fn() => PaymentPolicy::assertCanCapture(
                $stripe,
                $adyen,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
                $zero,
                $gbp,
                false,
                $gbp,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'capture: currency' => [
            static fn() => PaymentPolicy::assertCanCapture(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
                $zero,
                $gbp,
                false,
                $usd,
            ),
            self::FOREIGN_CURRENCY,
        ];

        yield 'submit: provider' => [
            static fn() => PaymentPolicy::assertCanSubmit(
                $stripe,
                $adyen,
                MethodFamily::Mandate,
                PaymentState::Initiated,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'submit: transition' => [
            static fn() => PaymentPolicy::assertCanSubmit(
                $stripe,
                $stripe,
                MethodFamily::Mandate,
                PaymentState::Submitted,
            ),
            'Cannot submit a payment in the submitted state.',
        ];

        yield 'confirm: provider' => [
            static fn() => PaymentPolicy::assertCanConfirm(
                $stripe,
                $adyen,
                $gbp,
                MethodFamily::Mandate,
                PaymentState::Submitted,
                $zero,
                $gbp,
                $gbp,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'confirm: currency' => [
            static fn() => PaymentPolicy::assertCanConfirm(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::Mandate,
                PaymentState::Submitted,
                $zero,
                $gbp,
                $usd,
            ),
            self::FOREIGN_CURRENCY,
        ];
        yield 'confirm: transition' => [
            static fn() => PaymentPolicy::assertCanConfirm(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::Mandate,
                PaymentState::Initiated,
                $zero,
                $gbp,
                $gbp,
            ),
            'Cannot confirm a payment in the initiated state.',
        ];
        yield 'confirm: ceiling' => [
            static fn() => PaymentPolicy::assertCanConfirm(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::Mandate,
                PaymentState::Submitted,
                $zero,
                $gbp,
                Money::of('100.01', 'GBP'),
            ),
            'The cumulative captured amount cannot exceed the authorized amount.',
        ];

        yield 'fail: provider' => [
            static fn() => PaymentPolicy::assertCanFail(
                $stripe,
                $adyen,
                MethodFamily::Instant,
                PaymentState::Initiated,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'fail: transition' => [
            static fn() => PaymentPolicy::assertCanFail(
                $stripe,
                $stripe,
                MethodFamily::Instant,
                PaymentState::Captured,
            ),
            'Cannot fail a payment in the captured state.',
        ];

        yield 'void: provider' => [
            static fn() => PaymentPolicy::assertCanVoid(
                $stripe,
                $adyen,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'void: transition' => [
            static fn() => PaymentPolicy::assertCanVoid(
                $stripe,
                $stripe,
                MethodFamily::AuthCapture,
                PaymentState::Initiated,
            ),
            'Cannot void a payment in the initiated state.',
        ];

        yield 'expire authorization: transition' => [
            static fn() => PaymentPolicy::assertCanExpireAuthorization(
                MethodFamily::AuthCapture,
                PaymentState::Initiated,
            ),
            'Cannot expire the authorization of a payment in the initiated state.',
        ];

        yield 'increment authorization: provider' => [
            static fn() => PaymentPolicy::assertCanIncrementAuthorization(
                $stripe,
                $adyen,
                $gbp,
                PaymentState::Authorized,
                false,
                Money::of('50.00', 'GBP'),
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'increment authorization: currency' => [
            static fn() => PaymentPolicy::assertCanIncrementAuthorization(
                $stripe,
                $stripe,
                $gbp,
                PaymentState::Authorized,
                false,
                Money::of('50.00', 'USD'),
            ),
            self::FOREIGN_CURRENCY,
        ];

        yield 'reverse authorization: provider' => [
            static fn() => PaymentPolicy::assertCanReverseAuthorization(
                $stripe,
                $adyen,
                $gbp,
                PaymentState::Authorized,
                false,
                $zero,
                $gbp,
                Money::of('40.00', 'GBP'),
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'reverse authorization: currency' => [
            static fn() => PaymentPolicy::assertCanReverseAuthorization(
                $stripe,
                $stripe,
                $gbp,
                PaymentState::Authorized,
                false,
                $zero,
                $gbp,
                Money::of('40.00', 'USD'),
            ),
            self::FOREIGN_CURRENCY,
        ];
        yield 'reverse authorization: undrawn hold' => [
            // 60.00 of the 100.00 hold is already drawn, so only 40.00 is left to give back.
            static fn() => PaymentPolicy::assertCanReverseAuthorization(
                $stripe,
                $stripe,
                $gbp,
                PaymentState::Captured,
                true,
                Money::of('60.00', 'GBP'),
                $gbp,
                Money::of('40.01', 'GBP'),
            ),
            'An authorization reversal cannot exceed the undrawn part of the hold.',
        ];

        yield 'dispute: provider' => [
            static fn() => PaymentPolicy::assertCanDispute(
                $stripe,
                $adyen,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Captured,
                $gbp,
                $gbp,
            ),
            self::MIXED_PROVIDERS,
        ];
        yield 'dispute: currency' => [
            static fn() => PaymentPolicy::assertCanDispute(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Captured,
                $gbp,
                $usd,
            ),
            self::FOREIGN_CURRENCY,
        ];
        yield 'dispute: transition' => [
            static fn() => PaymentPolicy::assertCanDispute(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Authorized,
                $gbp,
                $gbp,
            ),
            'Cannot dispute a payment in the authorized state.',
        ];
        yield 'dispute: within settled' => [
            static fn() => PaymentPolicy::assertCanDispute(
                $stripe,
                $stripe,
                $gbp,
                MethodFamily::AuthCapture,
                PaymentState::Captured,
                Money::of('50.00', 'GBP'),
                Money::of('50.01', 'GBP'),
            ),
            'A dispute cannot exceed the captured or confirmed amount.',
        ];

        yield 'dispute fee: provider' => [
            static fn() => PaymentPolicy::assertDisputeFeeCanBeCharged(
                $stripe,
                $adyen,
                true,
                Money::of('15.00', 'GBP'),
            ),
            self::MIXED_PROVIDERS,
        ];

        yield 'attach mandate: provider' => [
            static fn() => PaymentPolicy::assertMandateCanBeAttached($stripe, $adyen, PaymentState::Submitted, false),
            self::MIXED_PROVIDERS,
        ];
    }

    /** @param Closure(): void $command */
    #[Test]
    #[DataProvider('refusals')]
    public function everyGuardOfEveryCommandRefusesWithItsOwnReason(Closure $command, string $reason): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($reason);

        $command();
    }

    // --- spot-check that composed delegations still fire ---

    #[Test]
    public function authorizeRejectsAMismatchedProvider(): void
    {
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'This value belongs to provider adyen, but the payment was initiated against stripe; '
            . 'a payment stream cannot mix providers.',
        );

        PaymentPolicy::assertCanAuthorize(
            $this->stripe(),
            Provider::fromString('adyen'),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Initiated,
            $gbp,
            AuthorizationTerms::singleCapture($gbp),
        );
    }

    #[Test]
    public function captureRejectsAnAmountBeyondTheCeiling(): void
    {
        $gbp = $this->money();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The cumulative captured amount cannot exceed the authorized amount.');

        PaymentPolicy::assertCanCapture(
            $this->stripe(),
            $this->stripe(),
            $gbp,
            MethodFamily::AuthCapture,
            PaymentState::Authorized,
            $gbp, // already captured the full ceiling
            $gbp,
            true,
            Money::of('0.01', 'GBP'),
        );
    }
}
