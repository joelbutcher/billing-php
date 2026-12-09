<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\BalancePayoutTransactionFactory;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class CustomerBalanceWithdrawalTest extends TestCase
{
    private const int ACKNOWLEDGED_AT = 1_750_000_000;

    private const int PAID_AT = 1_750_000_100;

    private const int FAILED_AT = 1_750_000_200;

    #[Test]
    public function requestingAWithdrawalReservesTheMoneySoItCannotBeSpent(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'))
            ->when(static function (CustomerBalance $balance): void {
                $reserved = $balance->requestWithdrawal(self::id(), self::gbp('16.00'), self::charge(), self::room());

                self::assertTrue(self::gbp('16.00')->isEqualTo($reserved->expect('the balance covers it')));
            })
            ->then(self::requested('16.00'))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '4.00');
                self::assertSame(
                    WithdrawalState::Requested,
                    $balance->withdrawalState(self::id())->expect('the withdrawal was requested'),
                );
            });
    }

    #[Test]
    public function reservedMoneyCannotAlsoPayForAnOrder(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static function (CustomerBalance $balance): void {
                $applied = $balance->applyToOrder(OrderId::fromString('order-1'), self::gbp('5.00'));

                self::assertSame(
                    BalanceRejectionReason::InsufficientBalance,
                    $applied->expectErr('reserved money cannot be spent')->reason,
                );
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function withdrawingMoreThanTheBalanceIsRefusedAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::toppedUp('10.00'))
            ->when(static function (CustomerBalance $balance): void {
                $refused = $balance->requestWithdrawal(self::id(), self::gbp('16.00'), self::charge(), self::room());

                self::assertSame(
                    BalanceRejectionReason::InsufficientBalance,
                    $refused->expectErr('the withdrawal is refused')->reason,
                );
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '10.00'));
    }

    #[Test]
    public function withdrawingMoreThanTheTopUpCanStillRefundIsRefusedAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'))
            ->when(static function (CustomerBalance $balance): void {
                $refused = $balance->requestWithdrawal(
                    self::id(),
                    self::gbp('16.00'),
                    self::charge(),
                    new ChargeRefundability(self::gbp('20.00'), self::gbp('10.00')),
                );

                self::assertSame(
                    BalanceRejectionReason::ExceedsRefundable,
                    $refused->expectErr('the withdrawal is refused')->reason,
                );
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredRequestReservesNothingMoreAndSucceeds(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static function (CustomerBalance $balance): void {
                $again = $balance->requestWithdrawal(self::id(), self::gbp('16.00'), self::charge(), self::room());

                self::assertTrue(self::gbp('16.00')->isEqualTo($again->expect('a redelivery is accepted')));
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '4.00'));
    }

    #[Test]
    public function reusingAWithdrawalIdForAnotherAmountIsRefused(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('15.00'),
                self::charge(),
                self::room(),
            ))
            ->thenFailsWith(DomainException::class, 'already requested');
    }

    #[Test]
    public function theGatewaysAcknowledgementIsRecordedWithoutMovingMoney(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->submitWithdrawal(self::id(), self::ack()))
            ->then(self::submitted())
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '4.00');
                self::assertSame(
                    WithdrawalState::SubmittedToGateway,
                    $balance->withdrawalState(self::id())->expect('the withdrawal was requested'),
                );
            });
    }

    #[Test]
    public function anAcknowledgementFromAnotherGatewayThanTheTopUpsIsRefused(): void
    {
        $elsewhere = new GatewayAck(
            new ExternalRef(Provider::fromString('acme'), 'refund', 're_1'),
            Instant::of(self::ACKNOWLEDGED_AT),
        );

        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->submitWithdrawal(self::id(), $elsewhere))
            ->thenFailsWith(DomainException::class, 'acknowledged by acme');
    }

    #[Test]
    public function aWithdrawalCannotBeAcknowledgedTwice(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted())
            ->when(static fn(CustomerBalance $balance) => $balance->submitWithdrawal(self::id(), self::ack()))
            ->thenFailsWith(
                DomainException::class,
                'Cannot submit to the gateway a withdrawal in the submitted_to_gateway state',
            );
    }

    #[Test]
    public function aConfirmedRefundPaysTheWithdrawalAndProducesItsPayout(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted())
            ->when(static fn(CustomerBalance $balance) => $balance->markWithdrawalPaid(
                self::id(),
                Instant::of(self::PAID_AT),
            ))
            ->then(self::paid())
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '4.00');
                self::assertSame(
                    WithdrawalState::Paid,
                    $balance->withdrawalState(self::id())->expect('the withdrawal was requested'),
                );
                self::assertEquals(
                    BalancePayoutTransactionFactory::forWithdrawal(
                        CustomerBalanceId::fromString('bal-1'),
                        self::gbp('16.00'),
                        self::ack()->ref,
                        BalancePayoutTransactionFactory::transactionIdFor(
                            CustomerBalanceId::fromString('bal-1'),
                            self::id(),
                        ),
                        Instant::of(self::PAID_AT),
                    ),
                    $balance
                        ->producedWithdrawalTransaction(self::id())
                        ->expect('a paid withdrawal produces its payout'),
                );
            });
    }

    #[Test]
    public function aWithdrawalTheGatewayNeverAcceptedCannotBePaid(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->markWithdrawalPaid(
                self::id(),
                Instant::of(self::PAID_AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot mark paid a withdrawal in the requested state');
    }

    #[Test]
    public function aPaidWithdrawalCannotBePaidAgain(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted(), self::paid())
            ->when(static fn(CustomerBalance $balance) => $balance->markWithdrawalPaid(
                self::id(),
                Instant::of(self::PAID_AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot mark paid a withdrawal in the paid state');
    }

    #[Test]
    public function aDeclineStraightAwayPutsTheReservedMoneyBack(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->failWithdrawal(
                self::id(),
                self::declined(),
                Instant::of(self::FAILED_AT),
            ))
            ->then(self::failed())
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '20.00');
                self::assertSame(
                    WithdrawalState::Failed,
                    $balance->withdrawalState(self::id())->expect('the withdrawal was requested'),
                );
                self::assertTrue($balance->producedWithdrawalTransaction(self::id())->isNone());
            });
    }

    #[Test]
    public function aDeclineAfterTheGatewayAcceptedPutsTheReservedMoneyBack(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted())
            ->when(static fn(CustomerBalance $balance) => $balance->failWithdrawal(
                self::id(),
                self::declined(),
                Instant::of(self::FAILED_AT),
            ))
            ->then(self::failed())
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '20.00'));
    }

    #[Test]
    public function aLateConfirmationAfterAFailureIsRefusedForYouToEscalate(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted(), self::failed())
            ->when(static fn(CustomerBalance $balance) => $balance->markWithdrawalPaid(
                self::id(),
                Instant::of(self::PAID_AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot mark paid a withdrawal in the failed state');
    }

    #[Test]
    public function aPaidWithdrawalCannotFail(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted(), self::paid())
            ->when(static fn(CustomerBalance $balance) => $balance->failWithdrawal(
                self::id(),
                self::declined(),
                Instant::of(self::FAILED_AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot mark failed a withdrawal in the paid state');
    }

    #[Test]
    public function aWithdrawalNeverRequestedCannotBeMoved(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->submitWithdrawal(self::id(), self::ack()))
            ->thenFailsWith(DomainException::class, 'No withdrawal wd-1 has been requested on this balance.');
    }

    #[Test]
    public function aWithdrawalNeverRequestedHasNoStateAndNoPayout(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'))
            ->thenState(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->withdrawalState(self::id())->isNone());
                self::assertTrue($balance->producedWithdrawalTransaction(self::id())->isNone());
            });
    }

    #[Test]
    public function anUnpaidWithdrawalHasNoPayoutYet(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::submitted())
            ->thenState(static fn(CustomerBalance $balance) => self::assertTrue(
                $balance->producedWithdrawalTransaction(self::id())->isNone(),
            ));
    }

    #[Test]
    public function withdrawalsUnderDifferentIdsAreReservedSeparately(): void
    {
        $second = WithdrawalId::fromString('wd-2');

        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('10.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                $second,
                self::gbp('10.00'),
                self::charge(),
                self::room(),
            ))
            ->then(new BalanceWithdrawalRequested($second, self::gbp('10.00'), self::charge()))
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '0.00'));
    }

    #[Test]
    public function twoWithdrawalsAgainstOneChargeCannotTogetherExceedItsCapture(): void
    {
        self::scenario()
            ->given(self::toppedUp('50.00'), self::requested('15.00'))
            ->when(static function (CustomerBalance $balance): void {
                $refused = $balance->requestWithdrawal(
                    WithdrawalId::fromString('wd-2'),
                    self::gbp('15.00'),
                    self::charge(),
                    self::room(),
                );

                self::assertSame(
                    BalanceRejectionReason::ExceedsRefundable,
                    $refused->expectErr('£30 against a £20 capture')->reason,
                );
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '35.00'));
    }

    #[Test]
    public function aPaidWithdrawalStillCountsAgainstTheCharge(): void
    {
        self::scenario()
            ->given(self::toppedUp('50.00'), self::requested('15.00'), self::submitted(), self::paid())
            ->when(static fn(CustomerBalance $balance) => self::assertTrue(
                $balance
                    ->requestWithdrawal(
                        WithdrawalId::fromString('wd-2'),
                        self::gbp('15.00'),
                        self::charge(),
                        self::room(),
                    )
                    ->isErr(),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aFailedWithdrawalNoLongerCountsAgainstTheCharge(): void
    {
        $second = WithdrawalId::fromString('wd-2');

        self::scenario()
            ->given(self::toppedUp('50.00'), self::requested('15.00'), self::failed())
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                $second,
                self::gbp('15.00'),
                self::charge(),
                self::room(),
            ))
            ->then(new BalanceWithdrawalRequested($second, self::gbp('15.00'), self::charge()));
    }

    #[Test]
    public function withdrawalsOnAnotherChargeDoNotCountAgainstThisOne(): void
    {
        $second = WithdrawalId::fromString('wd-2');
        $otherCharge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_2');

        self::scenario()
            ->given(self::toppedUp('15.00'), self::toppedUpBy($otherCharge, '35.00'), self::requested('15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                $second,
                self::gbp('15.00'),
                $otherCharge,
                self::room(),
            ))
            ->then(new BalanceWithdrawalRequested($second, self::gbp('15.00'), $otherCharge));
    }

    #[Test]
    public function theSameRequestAfterAFailureIsRefusedAndReservesNothing(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::requested('16.00'), self::failed())
            ->when(static function (CustomerBalance $balance): void {
                $refused = $balance->requestWithdrawal(self::id(), self::gbp('16.00'), self::charge(), self::room());

                self::assertSame(
                    BalanceRejectionReason::WithdrawalAlreadyFailed,
                    $refused->expectErr('a retry needs a new id')->reason,
                );
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '20.00'));
    }

    #[Test]
    public function goodwillCannotBeCashedOutByNamingATopUpCharge(): void
    {
        // £20 of the £100 is cash from the card; the £80 goodwill never was, so it
        // cannot go back to the card however refundable the charge is.
        self::scenario()
            ->given(self::toppedUp('20.00'), self::goodwill('80.00'))
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '50.00'))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '100.00'));
    }

    #[Test]
    public function theCashATopUpFundedCanStillBeWithdrawnBesideGoodwill(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::goodwill('80.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    #[Test]
    public function aChargeThatToppedUpAnotherBalanceCannotBeNamed(): void
    {
        $someoneElses = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_other_customer');

        self::scenario()
            ->given(self::toppedUp('20.00'), self::goodwill('80.00'))
            ->when(self::refusedWith(BalanceRejectionReason::ChargeNotATopUp, '10.00', $someoneElses))
            ->thenNothingHappened();
    }

    #[Test]
    public function aChargeFromAnotherProviderWithTheSameIdIsNotTheTopUp(): void
    {
        $sameIdElsewhere = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');

        self::scenario()
            ->given(self::toppedUp('20.00'))
            ->when(self::refusedWith(BalanceRejectionReason::ChargeNotATopUp, '10.00', $sameIdElsewhere))
            ->thenNothingHappened();
    }

    #[Test]
    public function aPrepaymentThatNamesNoChargeCannotBeWithdrawn(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceCredited(
                    self::gbp('20.00'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')),
                ),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ChargeNotATopUp, '10.00'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aTopUpInAnotherCurrencyDoesNotFundThisOne(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(
                    Money::of('20.00', 'EUR'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), self::charge()),
                ),
                self::goodwill('20.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ChargeNotATopUp, '10.00'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aTopUpPushedToAProviderHeldBalanceIsNotWithdrawnFromTheInternalOne(): void
    {
        self::scenario()
            ->given(
                self::goodwill('20.00'),
                new BalanceGatewayCreditPushed(
                    self::gbp('20.00'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-ch_1'), self::charge()),
                    new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1'),
                ),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ChargeNotATopUp, '10.00'))
            ->thenNothingHappened();
    }

    #[Test]
    public function eachTopUpCapsTheWithdrawalsAgainstItsOwnCharge(): void
    {
        $second = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_2');

        self::scenario()
            ->given(self::toppedUp('20.00'), self::toppedUpBy($second, '30.00'))
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '25.00'))
            ->thenNothingHappened();
    }

    #[Test]
    public function twoCreditsFromTheSameChargeFundItTogether(): void
    {
        self::scenario()
            ->given(self::toppedUp('20.00'), self::toppedUp('5.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('25.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('25.00'));
    }

    #[Test]
    public function aChargedBackTopUpCannotBePaidBackToTheCardAgain(): void
    {
        // The dispute already took £8 of the top-up back to the card, so only £12 is left to withdraw.
        $payment = PaymentId::fromString('payment-ch_1');

        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('8.00'), self::gbp('0.00')),
                self::goodwill('80.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '12.01'))
            ->thenNothingHappened();
    }

    #[Test]
    public function whatAChargebackLeftOfTheTopUpCanStillBeWithdrawn(): void
    {
        $payment = PaymentId::fromString('payment-ch_1');

        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('8.00'), self::gbp('0.00')),
                self::goodwill('80.00'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('12.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('12.00'));
    }

    #[Test]
    public function nothingCanBeWithdrawnWhileTheCustomerStillOwesTheBalance(): void
    {
        // A chargeback the balance could not cover leaves £3 owed. A later top-up brings
        // fresh cash, but none of it leaves until the debt is settled.
        self::scenario()
            ->given(
                self::toppedUpBy(self::otherCharge(), '5.00'),
                new BalanceChargebackRecovered(
                    PaymentId::fromString('payment-ch_2'),
                    'dp_1',
                    self::gbp('5.00'),
                    self::gbp('3.00'),
                ),
                self::toppedUp('20.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::OwedOutstanding, '1.00'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aSettledDebtNoLongerHoldsBackAWithdrawal(): void
    {
        $payment = PaymentId::fromString('payment-ch_2');

        self::scenario()
            ->given(
                self::toppedUpBy(self::otherCharge(), '5.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('5.00'), self::gbp('3.00')),
                new BalanceChargebackRecoveryRestored($payment, 'dp_1', self::gbp('5.00'), self::gbp('3.00')),
                self::toppedUp('20.00'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    #[Test]
    public function aChargebackOnAnotherPaymentLeavesTheTopUpWhole(): void
    {
        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                self::goodwill('80.00'),
                new BalanceChargebackRecovered(
                    PaymentId::fromString('payment-9'),
                    'dp_1',
                    self::gbp('8.00'),
                    self::gbp('0.00'),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    #[Test]
    public function aWonDisputeMakesTheTopUpWithdrawableAgain(): void
    {
        $payment = PaymentId::fromString('payment-ch_1');

        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('5.00'), self::gbp('3.00')),
                new BalanceChargebackRecoveryRestored($payment, 'dp_1', self::gbp('5.00'), self::gbp('3.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    #[Test]
    public function cashSpentBeforeGoodwillArrivedCannotBeWithdrawnAsGoodwill(): void
    {
        // The £100 top-up paid for an £80 order; the £80 goodwill that followed is not
        // cash, so only the £20 of the top-up still on the balance can go back to the card.
        $order = OrderId::fromString('order-1');

        self::scenario()
            ->given(
                self::toppedUp('100.00'),
                new BalanceAppliedToOrder($order, self::gbp('80.00')),
                self::goodwill('80.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '20.01'))
            ->thenNothingHappened();
    }

    #[Test]
    public function spendingDrawsOnGoodwillBeforeCash(): void
    {
        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                self::goodwill('10.00'),
                new BalanceDebited(
                    self::gbp('10.00'),
                    Some(new ExternalRef(Provider::fromString('acme'), 'charge', 'use-1')),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    #[Test]
    public function spendingPastTheGoodwillDrawsOnTheCash(): void
    {
        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                self::goodwill('10.00'),
                new BalanceDebited(self::gbp('15.00')),
                self::goodwill('10.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '15.01'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aReversedOrderGivesBackTheCashItTook(): void
    {
        $order = OrderId::fromString('order-1');

        self::scenario()
            ->given(
                self::toppedUp('100.00'),
                new BalanceAppliedToOrder($order, self::gbp('80.00')),
                self::goodwill('80.00'),
                new BalanceApplicationReversed($order, self::gbp('80.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('100.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('100.00'));
    }

    #[Test]
    public function aReversedOrderGivesBackNoMoreCashThanItTook(): void
    {
        // The order took £10 of goodwill and £20 of cash; reversing it returns that £20
        // of cash and no more, so £20 of the £30 top-up is all that can be withdrawn.
        $order = OrderId::fromString('order-1');

        self::scenario()
            ->given(
                self::toppedUp('30.00'),
                self::goodwill('10.00'),
                new BalanceAppliedToOrder($order, self::gbp('30.00')),
                new BalanceDebited(self::gbp('10.00')),
                new BalanceApplicationReversed($order, self::gbp('30.00')),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '20.01'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aFailedWithdrawalPutsItsCashBack(): void
    {
        $second = WithdrawalId::fromString('wd-2');

        self::scenario()
            ->given(self::toppedUp('20.00'), self::goodwill('80.00'), self::requested('20.00'), self::failed())
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                $second,
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(new BalanceWithdrawalRequested($second, self::gbp('20.00'), self::charge()));
    }

    #[Test]
    public function aWonDisputeRestoresTheChargeItWasRecoveredFrom(): void
    {
        // The payment's credit is later repeated naming another charge; winning the
        // dispute gives the claim back to the charge it was taken from, not the new one.
        $payment = PaymentId::fromString('payment-ch_1');
        $second = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_2');

        self::scenario()
            ->given(
                self::toppedUp('50.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('50.00'), self::gbp('0.00')),
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::prepaymentFor($payment, $second)),
                self::goodwill('100.00'),
                new BalanceChargebackRecoveryRestored($payment, 'dp_1', self::gbp('50.00'), self::gbp('0.00')),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '20.01', $second))
            ->thenNothingHappened();
    }

    #[Test]
    public function aChargebackReachesEveryChargeItsPaymentCaptured(): void
    {
        // One payment captured twice; charging the whole payment back leaves neither
        // capture withdrawable, even once a later top-up brings fresh cash.
        $payment = PaymentId::fromString('payment-split');
        $first = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_a');
        $second = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_b');

        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::prepaymentFor($payment, $first)),
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::prepaymentFor($payment, $second)),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('100.00'), self::gbp('0.00')),
                self::toppedUp('80.00'),
            )
            ->when(self::refusedWith(BalanceRejectionReason::ExceedsTopUp, '0.01', $first))
            ->thenNothingHappened();
    }

    #[Test]
    public function aWonDisputeGivesEveryCaptureBackWhatItsChargebackTook(): void
    {
        $payment = PaymentId::fromString('payment-split');
        $first = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_a');
        $second = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_b');

        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::prepaymentFor($payment, $first)),
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::prepaymentFor($payment, $second)),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('100.00'), self::gbp('0.00')),
                new BalanceChargebackRecoveryRestored($payment, 'dp_1', self::gbp('100.00'), self::gbp('0.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('50.00'),
                $first,
                self::plenty(),
            ))
            ->then(new BalanceWithdrawalRequested(self::id(), self::gbp('50.00'), $first));
    }

    /**
     * The dispute took the top-up's cash back to the card, so the £50 spent afterwards
     * was goodwill; winning the dispute returns that cash, all of it withdrawable.
     */
    #[Test]
    public function aWonDisputeGivesTheCashBack(): void
    {
        $payment = PaymentId::fromString('payment-ch_1');

        self::scenario()
            ->given(
                self::toppedUp('20.00'),
                self::goodwill('50.00'),
                new BalanceChargebackRecovered($payment, 'dp_1', self::gbp('20.00'), self::gbp('0.00')),
                new BalanceDebited(self::gbp('50.00')),
                new BalanceChargebackRecoveryRestored($payment, 'dp_1', self::gbp('20.00'), self::gbp('0.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->requestWithdrawal(
                self::id(),
                self::gbp('20.00'),
                self::charge(),
                self::plenty(),
            ))
            ->then(self::requested('20.00'));
    }

    /**
     * @return AggregateScenario<CustomerBalance>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(CustomerBalance::class, CustomerBalanceId::fromString('bal-1'));
    }

    private static function id(): WithdrawalId
    {
        return WithdrawalId::fromString('wd-1');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function charge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    private static function otherCharge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_2');
    }

    private static function room(): ChargeRefundability
    {
        return new ChargeRefundability(self::gbp('20.00'), self::gbp('0.00'));
    }

    private static function ack(): GatewayAck
    {
        return new GatewayAck(
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            Instant::of(self::ACKNOWLEDGED_AT),
        );
    }

    private static function declined(): GatewayError
    {
        return new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined', false, None());
    }

    private static function toppedUp(string $amount): BalanceCredited
    {
        return self::toppedUpBy(self::charge(), $amount);
    }

    private static function toppedUpBy(ExternalRef $charge, string $amount): BalanceCredited
    {
        return new BalanceCredited(
            self::gbp($amount),
            CreditOrigin::prepaymentFor(PaymentId::fromString("payment-{$charge->id}"), $charge),
        );
    }

    private static function goodwill(string $amount): BalanceCredited
    {
        return new BalanceCredited(self::gbp($amount), CreditOrigin::of(CreditSource::Goodwill));
    }

    private static function plenty(): ChargeRefundability
    {
        return new ChargeRefundability(self::gbp('100.00'), self::gbp('0.00'));
    }

    /**
     * @return callable(CustomerBalance): void
     */
    private static function refusedWith(
        BalanceRejectionReason $reason,
        string $amount,
        ?ExternalRef $charge = null,
    ): callable {
        return static function (CustomerBalance $balance) use ($reason, $amount, $charge): void {
            $refused = $balance->requestWithdrawal(
                self::id(),
                self::gbp($amount),
                $charge ?? self::charge(),
                self::plenty(),
            );

            self::assertSame($reason, $refused->expectErr('the withdrawal is refused')->reason);
        };
    }

    private static function requested(string $amount): BalanceWithdrawalRequested
    {
        return new BalanceWithdrawalRequested(self::id(), self::gbp($amount), self::charge());
    }

    private static function submitted(): BalanceWithdrawalSubmitted
    {
        return new BalanceWithdrawalSubmitted(self::id(), self::ack()->ref, Instant::of(self::ACKNOWLEDGED_AT));
    }

    private static function paid(): BalanceWithdrawalPaid
    {
        return new BalanceWithdrawalPaid(
            self::id(),
            BalancePayoutTransactionFactory::transactionIdFor(CustomerBalanceId::fromString('bal-1'), self::id()),
            Instant::of(self::PAID_AT),
        );
    }

    private static function failed(): BalanceWithdrawalFailed
    {
        return new BalanceWithdrawalFailed(self::id(), self::declined(), Instant::of(self::FAILED_AT));
    }

    private static function assertAvailable(CustomerBalance $balance, string $expected): void
    {
        self::assertTrue(
            self::gbp($expected)->isEqualTo($balance->internalAvailableIn(self::gbp('0')->getCurrency())),
            "The spendable balance must be GBP {$expected}.",
        );
    }
}
