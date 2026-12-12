<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceHolding;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePolicy;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(CustomerBalancePolicy::class)]
final class CustomerBalancePolicyTest extends TestCase
{
    private function holdingOf(string $amount): BalanceHolding
    {
        return BalanceHolding::zero(Money::of('0.00', 'GBP')->getCurrency())->credit(Money::of($amount, 'GBP'));
    }

    #[Test]
    public function positiveMovementsPassForCreditPushAndIngest(): void
    {
        CustomerBalancePolicy::assertCanCredit(Money::of('10.00', 'GBP'));
        CustomerBalancePolicy::assertCanPushGatewayCredit(Money::of('10.00', 'GBP'));
        CustomerBalancePolicy::assertCanIngestGatewayApplication(Money::of('10.00', 'GBP'));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function creditRejectsANonPositiveAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A credit amount must be strictly positive.');

        CustomerBalancePolicy::assertCanCredit(Money::zero('GBP'));
    }

    #[Test]
    public function gatewayCreditPushRejectsANonPositiveAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A gateway credit amount must be strictly positive.');

        CustomerBalancePolicy::assertCanPushGatewayCredit(Money::zero('GBP'));
    }

    #[Test]
    public function gatewayApplicationIngestRejectsANonPositiveAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A gateway application amount must be strictly positive.');

        CustomerBalancePolicy::assertCanIngestGatewayApplication(Money::of('-1.00', 'GBP'));
    }

    #[Test]
    public function aDebitWithinTheAvailableBalancePasses(): void
    {
        CustomerBalancePolicy::assertCanDebit($this->holdingOf('100.00'), Money::of('100.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aDebitBeyondTheAvailableBalanceIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A debit cannot overdraw the available internal balance in that currency.');

        CustomerBalancePolicy::assertCanDebit($this->holdingOf('100.00'), Money::of('100.01', 'GBP'));
    }

    #[Test]
    public function aReversalAgainstAPreviousApplicationPasses(): void
    {
        CustomerBalancePolicy::assertReversalAllowed(Money::of('50.00', 'GBP'), Money::of('40.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aReversalWhenNothingWasAppliedIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A reversal cannot exceed the amount previously applied to the order in that currency.',
        );

        CustomerBalancePolicy::assertReversalAllowed(null, Money::of('40.00', 'GBP'));
    }

    #[Test]
    public function aReversalBeyondWhatWasAppliedIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A reversal cannot exceed the amount previously applied to the order in that currency.',
        );

        CustomerBalancePolicy::assertReversalAllowed(Money::of('50.00', 'GBP'), Money::of('50.01', 'GBP'));
    }

    #[Test]
    public function aChargeTheBalanceCoversIsDebited(): void
    {
        $decision = CustomerBalancePolicy::chargeDebit($this->holdingOf('10.00'), null, Money::of('10.00', 'GBP'));

        self::assertTrue($decision->expect('a covered charge is debited'));
    }

    #[Test]
    public function aChargeBeyondTheBalanceIsRejectedAsInsufficientRatherThanCapped(): void
    {
        $decision = CustomerBalancePolicy::chargeDebit($this->holdingOf('10.00'), null, Money::of('10.01', 'GBP'));

        self::assertTrue($decision->isErr());
        self::assertSame(BalanceRejectionReason::InsufficientBalance, $decision->unwrapErr()->reason);
    }

    #[Test]
    public function aChargeAlreadyDebitedForTheSameAmountIsNotDebitedAgainEvenOnceTheBalanceIsSpent(): void
    {
        $decision = CustomerBalancePolicy::chargeDebit(
            BalanceHolding::zero(Currency::of('GBP')),
            Money::of('4.00', 'GBP'),
            Money::of('4.00', 'GBP'),
        );

        self::assertFalse($decision->expect('a redelivered charge is accepted without a second debit'));
    }

    #[Test]
    public function aChargeAlreadyDebitedForADifferentAmountIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'This charge was already debited for GBP 4.00; it cannot be debited for GBP 5.00.',
        );

        CustomerBalancePolicy::chargeDebit(
            $this->holdingOf('20.00'),
            Money::of('4.00', 'GBP'),
            Money::of('5.00', 'GBP'),
        );
    }

    #[Test]
    public function aChargeAlreadyDebitedInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'This charge was already debited for GBP 4.00; it cannot be debited for EUR 4.00.',
        );

        CustomerBalancePolicy::chargeDebit(
            BalanceHolding::zero(Currency::of('EUR'))->credit(Money::of('20.00', 'EUR')),
            Money::of('4.00', 'GBP'),
            Money::of('4.00', 'EUR'),
        );
    }

    #[Test]
    public function aChargeDebitMustBeStrictlyPositive(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A charge debit must be strictly positive.');

        CustomerBalancePolicy::chargeDebit($this->holdingOf('20.00'), null, Money::zero('GBP'));
    }

    #[Test]
    public function aChargebackClaimMustBeStrictlyPositive(): void
    {
        CustomerBalancePolicy::assertCanRecoverChargeback(Money::of('0.01', 'GBP'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A chargeback claim must be strictly positive.');

        CustomerBalancePolicy::assertCanRecoverChargeback(Money::zero('GBP'));
    }

    #[Test]
    public function aShortfallWriteOffWithNoOpenClaimIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order order-1 has no open claim on this balance to write off.');

        CustomerBalancePolicy::refuseShortfallWriteOff(OrderId::fromString('order-1'));
    }

    #[Test]
    public function aBalanceWhoseCashCoversTheClaimGivesUpAllOfIt(): void
    {
        self::assertTrue(CustomerBalancePolicy::recoverable(
            $this->holdingOf('20.00'),
            Money::of('20.00', 'GBP'),
            Money::of('20.00', 'GBP'),
        )->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertTrue(CustomerBalancePolicy::recoverable(
            $this->holdingOf('30.00'),
            Money::of('30.00', 'GBP'),
            Money::of('20.00', 'GBP'),
        )->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aBalanceThatFallsShortGivesUpEverythingItHolds(): void
    {
        self::assertTrue(CustomerBalancePolicy::recoverable(
            $this->holdingOf('4.00'),
            Money::of('4.00', 'GBP'),
            Money::of('20.00', 'GBP'),
        )->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertTrue(
            CustomerBalancePolicy::recoverable(
                BalanceHolding::zero(Money::zero('GBP')->getCurrency()),
                Money::zero('GBP'),
                Money::of('20.00', 'GBP'),
            )->isZero(),
        );
    }

    #[Test]
    public function onlyCashIsGivenUpNeverCreditYouGranted(): void
    {
        // 30.00 held, 5.00 of it card cash: the chargeback takes 5.00 and the rest is owed.
        self::assertTrue(CustomerBalancePolicy::recoverable(
            $this->holdingOf('30.00'),
            Money::of('5.00', 'GBP'),
            Money::of('20.00', 'GBP'),
        )->isEqualTo(Money::of('5.00', 'GBP')));
    }

    #[Test]
    public function aRecordedRecoveryCanBeRestored(): void
    {
        $recovery = new BalanceChargebackRecovered(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('4.00', 'GBP'),
            Money::of('16.00', 'GBP'),
        );

        self::assertSame($recovery, CustomerBalancePolicy::assertRecovered($recovery));
    }

    #[Test]
    public function aRecoveryThatWasNeverRecordedCannotBeRestored(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'No chargeback recovery is recorded on this balance for that payment and dispute.',
        );

        CustomerBalancePolicy::assertRecovered(null);
    }

    #[Test]
    public function aShortfallMustBeStrictlyPositive(): void
    {
        CustomerBalancePolicy::assertCanRecordShortfall(Money::of('0.01', 'GBP'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A shortfall must be strictly positive.');

        CustomerBalancePolicy::assertCanRecordShortfall(Money::zero('GBP'));
    }

    #[Test]
    public function newCreditSettlesDebtBeforeClaimsAndEachOldestFirst(): void
    {
        $settled = CustomerBalancePolicy::settleFromCredit(
            Money::of('25.00', 'GBP'),
            ['debt-1' => Money::of('10.00', 'GBP'), 'debt-2' => Money::of('5.00', 'GBP')],
            ['order-1' => Money::of('4.00', 'GBP'), 'order-2' => Money::of('6.00', 'GBP')],
        );

        self::assertSame(['debt-1', 'debt-2'], Vec\keys($settled['debts']));
        self::assertTrue($settled['debts']['debt-1']->isEqualTo(Money::of('10.00', 'GBP')));
        self::assertTrue($settled['debts']['debt-2']->isEqualTo(Money::of('5.00', 'GBP')));
        self::assertSame(['order-1', 'order-2'], Vec\keys($settled['claims']));
        self::assertTrue($settled['claims']['order-1']->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertTrue($settled['claims']['order-2']->isEqualTo(Money::of('6.00', 'GBP')));
    }

    #[Test]
    public function creditThatRunsOutPaysPartOfOneClaimAndNothingOfTheRest(): void
    {
        $settled = CustomerBalancePolicy::settleFromCredit(
            Money::of('13.00', 'GBP'),
            ['debt-1' => Money::of('10.00', 'GBP')],
            ['order-1' => Money::of('4.00', 'GBP'), 'order-2' => Money::of('6.00', 'GBP')],
        );

        self::assertSame(['debt-1'], Vec\keys($settled['debts']));
        self::assertSame(['order-1'], Vec\keys($settled['claims']));
        self::assertTrue($settled['claims']['order-1']->isEqualTo(Money::of('3.00', 'GBP')));
    }

    #[Test]
    public function creditSmallerThanTheDebtSettlesNoClaim(): void
    {
        $settled = CustomerBalancePolicy::settleFromCredit(
            Money::of('7.00', 'GBP'),
            ['debt-1' => Money::of('10.00', 'GBP')],
            ['order-1' => Money::of('4.00', 'GBP')],
        );

        self::assertTrue($settled['debts']['debt-1']->isEqualTo(Money::of('7.00', 'GBP')));
        self::assertSame([], $settled['claims']);
    }

    #[Test]
    public function creditLargerThanEverythingOwedSettlesExactlyWhatIsOwed(): void
    {
        $settled = CustomerBalancePolicy::settleFromCredit(
            Money::of('100.00', 'GBP'),
            [],
            ['order-1' => Money::of('4.00', 'GBP')],
        );

        self::assertSame([], $settled['debts']);
        self::assertTrue($settled['claims']['order-1']->isEqualTo(Money::of('4.00', 'GBP')));
    }

    #[Test]
    public function aRestorationGivesBackWhatWasRecoveredAndWhatWasSettledSince(): void
    {
        $restored = CustomerBalancePolicy::restorationOf(
            new BalanceChargebackRecovered(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            Money::of('7.00', 'GBP'),
            Money::of('2.00', 'GBP'),
            Money::of('3.00', 'GBP'),
        );

        self::assertSame('payment-1', $restored->payment->value);
        self::assertSame('gw-dispute-1', $restored->dispute);
        self::assertTrue($restored->restored->isEqualTo(Money::of('11.00', 'GBP')));
        self::assertTrue($restored->cleared->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertTrue($restored->paidElsewhere->isEqualTo(Money::of('2.00', 'GBP')));
        self::assertTrue($restored->writtenOff->isEqualTo(Money::of('3.00', 'GBP')));
        self::assertTrue($restored->claim()->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function debtCanBeClearedOutsideTheBalanceUpToWhatIsStillOwed(): void
    {
        CustomerBalancePolicy::assertCanClearOwed(Money::of('6.00', 'GBP'), Money::of('6.00', 'GBP'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot clear GBP 6.01 of debt outside the balance: more than the GBP 6.00 still owed.',
        );

        CustomerBalancePolicy::assertCanClearOwed(Money::of('6.00', 'GBP'), Money::of('6.01', 'GBP'));
    }

    #[Test]
    public function debtClearedOutsideTheBalanceMustBeStrictlyPositive(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Debt cleared outside the balance must be strictly positive.');

        CustomerBalancePolicy::assertCanClearOwed(Money::of('6.00', 'GBP'), Money::zero('GBP'));
    }

    #[Test]
    public function aNewReferenceIsNeverARedelivery(): void
    {
        self::assertFalse(CustomerBalancePolicy::isClearanceRedelivery(null, Money::of('5.00', 'GBP'), 'inv-1'));
    }

    #[Test]
    public function theSameReferenceForTheSameAmountIsARedelivery(): void
    {
        self::assertTrue(CustomerBalancePolicy::isClearanceRedelivery(
            Money::of('5.00', 'GBP'),
            Money::of('5.00', 'GBP'),
            'inv-1',
        ));
    }

    #[Test]
    public function theSameReferenceForAnotherAmountIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Reference inv-1 already cleared GBP 5.00 of this debt, so it cannot clear GBP 6.00.',
        );

        CustomerBalancePolicy::isClearanceRedelivery(Money::of('5.00', 'GBP'), Money::of('6.00', 'GBP'), 'inv-1');
    }

    #[Test]
    public function theSameReferenceInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Reference inv-1 already cleared GBP 5.00 of this debt, so it cannot clear EUR 5.00.',
        );

        CustomerBalancePolicy::isClearanceRedelivery(Money::of('5.00', 'GBP'), Money::of('5.00', 'EUR'), 'inv-1');
    }

    #[Test]
    public function debtClearedOutsideTheBalanceIsHeldUnderTheReferenceItNames(): void
    {
        self::assertSame('inv-1', CustomerBalancePolicy::clearanceReference('inv-1'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Debt cleared outside the balance must name the reference it is held under.');

        CustomerBalancePolicy::clearanceReference('');
    }

    #[Test]
    public function anApplicationMayNameItselfOrNothing(): void
    {
        self::assertSame('draw-1', CustomerBalancePolicy::namedApplication('draw-1'));
        self::assertNull(CustomerBalancePolicy::namedApplication(null));
    }

    #[Test]
    public function anApplicationCannotBeNamedByAnEmptyIdentity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An application must be named by a non-empty identity.');

        CustomerBalancePolicy::namedApplication('');
    }

    #[Test]
    public function anApplicationCannotTakeTheNameOfAShortfallSettlement(): void
    {
        self::assertSame('a-shortfall:1', CustomerBalancePolicy::namedApplication('a-shortfall:1'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The "shortfall:" prefix is reserved for the payments a balance makes towards a claim; '
            . '"shortfall:order-1:1" cannot name an application you make.',
        );

        CustomerBalancePolicy::namedApplication('shortfall:order-1:1');
    }

    #[Test]
    public function eachPaymentTowardsAClaimIsNamedByItsOrderAndItsPlaceAmongThePayments(): void
    {
        self::assertSame('shortfall:order-1:1', CustomerBalancePolicy::shortfallSettlement(
            OrderId::fromString('order-1'),
            1,
        ));
        self::assertSame('shortfall:order-1:2', CustomerBalancePolicy::shortfallSettlement(
            OrderId::fromString('order-1'),
            2,
        ));
        self::assertSame('shortfall:order-2:1', CustomerBalancePolicy::shortfallSettlement(
            OrderId::fromString('order-2'),
            1,
        ));
    }
}
