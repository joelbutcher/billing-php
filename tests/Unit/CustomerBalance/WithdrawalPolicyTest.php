<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceHolding;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePolicy;
use JoelButcher\Billing\Core\CustomerBalance\TopUpFunding;
use JoelButcher\Billing\Core\CustomerBalance\WithdrawalRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Result\Result;

#[CoversClass(CustomerBalancePolicy::class)]
#[CoversClass(WithdrawalRequest::class)]
final class WithdrawalPolicyTest extends TestCase
{
    #[Test]
    public function aWithdrawalTheBalanceAndTheTopUpCanBothCoverIsRecorded(): void
    {
        $decision = self::decide(
            $this->holding('16.00'),
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '4.00'),
        );

        self::assertTrue($decision->expect('a covered withdrawal is recorded'));
    }

    #[Test]
    public function aWithdrawalOfMoreThanTheBalanceIsRefusedRatherThanCapped(): void
    {
        $decision = self::decide(
            $this->holding('16.00'),
            null,
            $this->request('16.01'),
            $this->refundability('20.00', '0.00'),
        );

        self::assertSame(
            BalanceRejectionReason::InsufficientBalance,
            $decision->expectErr('the withdrawal is refused')->reason,
        );
    }

    #[Test]
    public function aWithdrawalOfMoreThanTheTopUpCanStillRefundIsRefused(): void
    {
        $decision = self::decide(
            $this->holding('20.00'),
            null,
            $this->request('16.01'),
            $this->refundability('20.00', '4.00'),
        );

        self::assertSame(
            BalanceRejectionReason::ExceedsRefundable,
            $decision->expectErr('the withdrawal is refused')->reason,
        );
    }

    #[Test]
    public function exactlyWhatTheTopUpCanStillRefundIsAllowed(): void
    {
        $decision = self::decide(
            $this->holding('20.00'),
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '4.00'),
        );

        self::assertTrue($decision->expect('the remaining refundable amount can be withdrawn'));
    }

    #[Test]
    public function theBalanceIsCheckedBeforeTheTopUp(): void
    {
        $decision = self::decide(
            $this->holding('10.00'),
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '10.00'),
        );

        self::assertSame(
            BalanceRejectionReason::InsufficientBalance,
            $decision->expectErr('the withdrawal is refused')->reason,
        );
    }

    #[Test]
    public function theSameRequestDeliveredAgainRecordsNothingAndSucceeds(): void
    {
        $decision = self::decide(
            BalanceHolding::zero(Currency::of('GBP')),
            $this->request('16.00'),
            $this->request('16.00'),
            $this->refundability('20.00', '20.00'),
        );

        self::assertFalse($decision->expect('a redelivered request succeeds'));
    }

    #[Test]
    public function reusingAWithdrawalIdForADifferentAmountIsAProgrammerError(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'This withdrawal was already requested for GBP 16.00 against stripe charge ch_1; '
            . 'it cannot be requested for GBP 15.00 against stripe charge ch_1.',
        );

        self::decide(
            $this->holding('20.00'),
            $this->request('16.00'),
            $this->request('15.00'),
            $this->refundability('20.00', '0.00'),
        );
    }

    #[Test]
    public function reusingAWithdrawalIdAgainstADifferentChargeIsAProgrammerError(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('it cannot be requested for GBP 16.00 against stripe charge ch_2.');

        self::decide(
            $this->holding('20.00'),
            $this->request('16.00'),
            $this->request('16.00', 'ch_2'),
            $this->refundability('20.00', '0.00'),
        );
    }

    #[Test]
    public function reusingAWithdrawalIdInAnotherCurrencyIsAProgrammerError(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('it cannot be requested for EUR 16.00 against stripe charge ch_1.');

        self::decide(
            BalanceHolding::zero(Currency::of('EUR'))->credit(Money::of('20.00', 'EUR')),
            $this->request('16.00'),
            new WithdrawalRequest(Money::of('16.00', 'EUR'), $this->charge('ch_1')),
            new ChargeRefundability(Money::of('20.00', 'EUR'), Money::of('0.00', 'EUR')),
        );
    }

    #[Test]
    public function aNonPositiveWithdrawalIsAProgrammerError(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A withdrawal must be strictly positive.');

        self::decide($this->holding('20.00'), null, $this->request('0.00'), $this->refundability('20.00', '0.00'));
    }

    #[Test]
    public function earlierWithdrawalsOnTheSameChargeCountAgainstWhatItCanStillRefund(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('50.00'),
            null,
            null,
            $this->request('15.00'),
            $this->refundability('20.00', '0.00'),
            $this->topUp('100.00'),
            Money::of('15.00', 'GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ExceedsRefundable,
            $decision->expectErr('£30 against a £20 capture')->reason,
        );
    }

    #[Test]
    public function earlierWithdrawalsCanTakeTheChargeExactlyToItsCapture(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('50.00'),
            null,
            null,
            $this->request('5.00'),
            $this->refundability('20.00', '0.00'),
            $this->topUp('100.00'),
            Money::of('15.00', 'GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertTrue($decision->expect('£20 against a £20 capture is allowed'));
    }

    #[Test]
    public function theSameRequestAfterItFailedIsRefusedSoARetryGetsANewId(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('20.00'),
            $this->request('16.00'),
            WithdrawalState::Failed,
            $this->request('16.00'),
            $this->refundability('20.00', '0.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::WithdrawalAlreadyFailed,
            $decision->expectErr('a failed withdrawal is not reopened')->reason,
        );
    }

    #[Test]
    #[DataProvider('openOrPaid')]
    public function theSameRequestWhileOpenOrPaidIsARedelivery(WithdrawalState $state): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            BalanceHolding::zero(Currency::of('GBP')),
            $this->request('16.00'),
            $state,
            $this->request('16.00'),
            $this->refundability('20.00', '20.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertFalse($decision->expect('a redelivery succeeds'));
    }

    /**
     * @return iterable<string, array{WithdrawalState}>
     */
    public static function openOrPaid(): iterable
    {
        yield 'requested' => [WithdrawalState::Requested];
        yield 'submitted' => [WithdrawalState::SubmittedToGateway];
        yield 'paid' => [WithdrawalState::Paid];
    }

    #[Test]
    public function aDifferentRequestUnderAFailedIdIsStillAProgrammerError(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('it cannot be requested for GBP 15.00');

        CustomerBalancePolicy::withdrawal(
            $this->holding('20.00'),
            $this->request('16.00'),
            WithdrawalState::Failed,
            $this->request('15.00'),
            $this->refundability('20.00', '0.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );
    }

    #[Test]
    public function aChargeThatDidNotTopUpThisBalanceIsRefused(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('50.00'),
            null,
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '0.00'),
            null,
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ChargeNotATopUp,
            $decision->expectErr('only a charge that topped this balance up can be refunded')->reason,
        );
    }

    #[Test]
    public function whetherTheChargeToppedUpThisBalanceIsCheckedFirst(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            BalanceHolding::zero(Currency::of('GBP')),
            null,
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '20.00'),
            null,
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ChargeNotATopUp,
            $decision->expectErr('the charge is checked before the balance')->reason,
        );
    }

    #[Test]
    public function aRedeliveryIsAcceptedWithoutCheckingTheChargeAgain(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            BalanceHolding::zero(Currency::of('GBP')),
            $this->request('16.00'),
            WithdrawalState::Requested,
            $this->request('16.00'),
            $this->refundability('20.00', '20.00'),
            null,
            Money::of('16.00', 'GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertFalse($decision->expect('a redelivery succeeds'));
    }

    #[Test]
    public function aWithdrawalOfMoreThanTheTopUpFundedIsRefusedEvenWhenTheBalanceHoldsMore(): void
    {
        // The rest of the balance is goodwill: it was never cash from this card, so it
        // cannot go back to it.
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('20.01'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('20.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ExceedsTopUp,
            $decision->expectErr('only the cash the top-up funded can be withdrawn')->reason,
        );
    }

    #[Test]
    public function exactlyWhatTheTopUpFundedCanBeWithdrawn(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('20.00'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('20.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertTrue($decision->expect('the whole top-up can be withdrawn'));
    }

    #[Test]
    public function earlierWithdrawalsOnTheChargeComeOffWhatTheTopUpFunded(): void
    {
        $refused = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('5.01'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('20.00'),
            Money::of('15.00', 'GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );
        $allowed = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('5.00'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('20.00'),
            Money::of('15.00', 'GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(BalanceRejectionReason::ExceedsTopUp, $refused->expectErr('£20.01 of a £20 top-up')->reason);
        self::assertTrue($allowed->expect('£20 of a £20 top-up'));
    }

    #[Test]
    public function theBalanceIsCheckedBeforeWhatTheTopUpFunded(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('10.00'),
            null,
            null,
            $this->request('16.00'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('5.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::InsufficientBalance,
            $decision->expectErr('the balance is checked first')->reason,
        );
    }

    #[Test]
    public function whatTheTopUpFundedIsCheckedBeforeWhatTheChargeCanRefund(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '10.00'),
            $this->topUp('10.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ExceedsTopUp,
            $decision->expectErr('the top-up is checked before refundability')->reason,
        );
    }

    #[Test]
    public function aWithdrawalOfMoreThanTheCashStillOnTheBalanceIsRefused(): void
    {
        // The top-up funded £100, but £80 of it was spent before goodwill took its place.
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('20.01'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('20.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertSame(
            BalanceRejectionReason::ExceedsTopUp,
            $decision->expectErr('spent cash cannot be withdrawn')->reason,
        );
    }

    #[Test]
    public function exactlyTheCashStillOnTheBalanceCanBeWithdrawn(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('100.00'),
            null,
            null,
            $this->request('20.00'),
            $this->refundability('100.00', '0.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('20.00', 'GBP'),
            Money::zero('GBP'),
        );

        self::assertTrue($decision->expect('the unspent cash can be withdrawn'));
    }

    #[Test]
    public function onlyWithdrawalsThatHaveNotFailedOnTheSameChargeAndCurrencyCountAgainstIt(): void
    {
        $withdrawals = [
            [$this->request('100.00'), WithdrawalState::Failed],
            [$this->request('5.00'), WithdrawalState::Requested],
            [$this->request('200.00', 'ch_2'), WithdrawalState::Paid],
            [$this->request('6.00'), WithdrawalState::SubmittedToGateway],
            [new WithdrawalRequest(Money::of('300.00', 'EUR'), $this->charge('ch_1')), WithdrawalState::Paid],
            [$this->request('7.00'), WithdrawalState::Paid],
        ];

        self::assertEquals(
            Money::of('18.00', 'GBP'),
            CustomerBalancePolicy::withdrawnFromCharge($this->charge('ch_1'), Currency::of('GBP'), $withdrawals),
        );
    }

    #[Test]
    public function aChargeWithNoWithdrawalsHasHadNothingWithdrawn(): void
    {
        self::assertEquals(
            Money::zero('GBP'),
            CustomerBalancePolicy::withdrawnFromCharge($this->charge('ch_1'), Currency::of('GBP'), []),
        );
    }

    #[Test]
    public function aChargebackIsSpreadAcrossEveryChargeItsPaymentFundedInOrder(): void
    {
        $spread = CustomerBalancePolicy::chargebackAcrossTopUps(
            ['a' => $this->topUp('50.00'), 'b' => $this->topUp('50.00')],
            Money::of('70.00', 'GBP'),
        );

        self::assertEquals(['a' => Money::of('50.00', 'GBP'), 'b' => Money::of('20.00', 'GBP')], $spread);
    }

    #[Test]
    public function aChargebackTakesOnlyWhatEachChargeHasLeft(): void
    {
        $spread = CustomerBalancePolicy::chargebackAcrossTopUps(
            ['a' => $this->topUp('50.00')->afterChargeback(Money::of('30.00', 'GBP')), 'b' => $this->topUp('50.00')],
            Money::of('40.00', 'GBP'),
        );

        self::assertEquals(['a' => Money::of('20.00', 'GBP'), 'b' => Money::of('20.00', 'GBP')], $spread);
    }

    #[Test]
    public function aClaimBeyondWhatTheChargesHaveLeftLandsOnTheLast(): void
    {
        $spread = CustomerBalancePolicy::chargebackAcrossTopUps(
            ['a' => $this->topUp('50.00'), 'b' => $this->topUp('50.00')],
            Money::of('120.00', 'GBP'),
        );

        self::assertEquals(['a' => Money::of('50.00', 'GBP'), 'b' => Money::of('70.00', 'GBP')], $spread);
    }

    #[Test]
    public function aClaimTheFirstChargeCoversLeavesTheRestUntouched(): void
    {
        $spread = CustomerBalancePolicy::chargebackAcrossTopUps(
            ['a' => $this->topUp('50.00'), 'b' => $this->topUp('50.00')],
            Money::of('50.00', 'GBP'),
        );

        self::assertEquals(['a' => Money::of('50.00', 'GBP')], $spread);
    }

    #[Test]
    public function anyAmountTheCustomerStillOwesRefusesTheWithdrawal(): void
    {
        $decision = $this->decideOwing($this->holding('20.00'), $this->topUp('100.00'), '0.01');

        self::assertSame(
            BalanceRejectionReason::OwedOutstanding,
            $decision->expectErr('a penny owed is still owed')->reason,
        );
    }

    #[Test]
    public function whatIsOwedIsAnsweredBeforeAnInsufficientBalance(): void
    {
        $decision = $this->decideOwing(BalanceHolding::zero(Currency::of('GBP')), $this->topUp('100.00'), '30.00');

        self::assertSame(
            BalanceRejectionReason::OwedOutstanding,
            $decision->expectErr('the debt is the reason, not the empty balance')->reason,
        );
    }

    #[Test]
    public function aChargeThatToppedNothingUpIsAnsweredBeforeWhatIsOwed(): void
    {
        $decision = $this->decideOwing($this->holding('20.00'), null, '30.00');

        self::assertSame(
            BalanceRejectionReason::ChargeNotATopUp,
            $decision->expectErr('the wrong charge is the reason')->reason,
        );
    }

    #[Test]
    public function aRedeliveryStillAnswersWhileTheCustomerOwes(): void
    {
        $decision = CustomerBalancePolicy::withdrawal(
            $this->holding('20.00'),
            $this->request('16.00'),
            WithdrawalState::Requested,
            $this->request('16.00'),
            $this->refundability('20.00', '0.00'),
            $this->topUp('100.00'),
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::of('30.00', 'GBP'),
        );

        self::assertFalse($decision->expect('a redelivery records nothing and refuses nothing'));
    }

    #[Test]
    public function aPaymentThatFundedNoChargeSpreadsNothing(): void
    {
        self::assertSame([], CustomerBalancePolicy::chargebackAcrossTopUps([], Money::of('50.00', 'GBP')));
    }

    /**
     * Decides with no earlier withdrawals against the charge, and treats an earlier
     * request under the same id as still open.
     *
     * @return Result<bool, \JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection>
     */
    private static function decide(
        BalanceHolding $internal,
        ?WithdrawalRequest $previous,
        WithdrawalRequest $request,
        ChargeRefundability $refundability,
    ): Result {
        return CustomerBalancePolicy::withdrawal(
            $internal,
            $previous,
            $previous === null ? null : WithdrawalState::Requested,
            $request,
            $refundability,
            TopUpFunding::of(Money::of('100.00', $request->amount->getCurrency())),
            Money::zero($request->amount->getCurrency()),
            Money::of('1000.00', $request->amount->getCurrency()),
            Money::zero($request->amount->getCurrency()),
        );
    }

    /**
     * @return Result<bool, \JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection>
     */
    private function decideOwing(BalanceHolding $internal, ?TopUpFunding $topUp, string $owed): Result
    {
        return CustomerBalancePolicy::withdrawal(
            $internal,
            null,
            null,
            $this->request('16.00'),
            $this->refundability('20.00', '0.00'),
            $topUp,
            Money::zero('GBP'),
            Money::of('1000.00', 'GBP'),
            Money::of($owed, 'GBP'),
        );
    }

    private function topUp(string $funded): TopUpFunding
    {
        return TopUpFunding::of(Money::of($funded, 'GBP'));
    }

    private function holding(string $amount): BalanceHolding
    {
        return BalanceHolding::zero(Currency::of('GBP'))->credit(Money::of($amount, 'GBP'));
    }

    private function request(string $amount, string $charge = 'ch_1'): WithdrawalRequest
    {
        return new WithdrawalRequest(Money::of($amount, 'GBP'), $this->charge($charge));
    }

    private function charge(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private function refundability(string $captured, string $refunded): ChargeRefundability
    {
        return new ChargeRefundability(Money::of($captured, 'GBP'), Money::of($refunded, 'GBP'));
    }
}
