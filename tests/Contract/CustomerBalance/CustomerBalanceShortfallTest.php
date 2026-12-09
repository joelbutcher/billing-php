<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversNothing]
final class CustomerBalanceShortfallTest extends TestCase
{
    // --- Opting in -------------------------------------------------------

    #[Test]
    public function aBalanceSettlesNothingUntilItIsOptedIn(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => self::assertFalse($balance->settlesShortfallsFromCredit()))
            ->thenNothingHappened();
    }

    #[Test]
    public function optingInIsRecorded(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->settleShortfallsFromCredit())
            ->then(new BalanceShortfallSettlementEnabled())
            ->andState(static fn(CustomerBalance $balance) => self::assertTrue(
                $balance->settlesShortfallsFromCredit(),
            ));
    }

    #[Test]
    public function optingInTwiceRecordsNothingMore(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled())
            ->when(static fn(CustomerBalance $balance) => $balance->settleShortfallsFromCredit())
            ->thenNothingHappened();
    }

    #[Test]
    public function optingOutIsRecorded(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled())
            ->when(static fn(CustomerBalance $balance) => $balance->stopSettlingShortfallsFromCredit())
            ->then(new BalanceShortfallSettlementDisabled())
            ->andState(static fn(CustomerBalance $balance) => self::assertFalse(
                $balance->settlesShortfallsFromCredit(),
            ));
    }

    #[Test]
    public function optingOutOfWhatWasNeverOnRecordsNothing(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->stopSettlingShortfallsFromCredit())
            ->thenNothingHappened();
    }

    #[Test]
    public function aCreditAfterOptingOutSettlesNothing(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallSettlementDisabled(),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::topUp()))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '20.00');
                self::assertOutstanding($balance, 'order-1', '4.00');
            });
    }

    // --- Recording claims ------------------------------------------------

    #[Test]
    public function aShortfallIsRecordedAsTheFirstClaim(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled())
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('4.00'),
            ))
            ->then(self::claimed('order-1', '4.00', 1))
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-1', '4.00'));
    }

    #[Test]
    public function eachClaimIsNumberedAfterTheLastOneRecorded(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                self::claimed('order-2', '6.00', 2),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-3'),
                self::gbp('1.00'),
            ))
            ->then(self::claimed('order-3', '1.00', 3));
    }

    #[Test]
    public function aSecondClaimForTheSameOrderRecordsNothing(): void
    {
        self::scenario()
            ->given(self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('4.00'),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aClaimOnceReleasedIsNotRecordedAgain(): void
    {
        self::scenario()
            ->given(
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('4.00'),
                    self::gbp('0.00'),
                    ShortfallReleaseReason::OptedOut,
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('4.00'),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aNonPositiveShortfallIsRefusedAndRecordsNothing(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('0.00'),
            ))
            ->thenFailsWith(DomainException::class, 'A shortfall must be strictly positive.');
    }

    #[Test]
    public function anOrderWithNoClaimHasNothingOutstanding(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => self::assertTrue(
                $balance->shortfallOutstandingFor(self::order('order-1'))->isNone(),
            ))
            ->thenNothingHappened();
    }

    // --- Settling claims from credit ------------------------------------

    #[Test]
    public function aCreditWithoutTheOptionLeavesEveryClaimOpenAndSpendsNothing(): void
    {
        self::scenario()
            ->given(self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::topUp()))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '20.00');
                self::assertOutstanding($balance, 'order-1', '4.00');
            });
    }

    #[Test]
    public function aCreditPaysAnOpenClaimBeforeAnyOfItIsSpendable(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::topUp()), self::settled('order-1', '4.00', 1))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '16.00');
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
            });
    }

    #[Test]
    public function aCreditSmallerThanTheClaimPaysPartOfIt(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('3.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('3.00'), self::topUp()), self::settled('order-1', '3.00', 1))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '0.00');
                self::assertOutstanding($balance, 'order-1', '1.00');
            });
    }

    #[Test]
    public function claimsArePaidOldestFirst(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                self::claimed('order-2', '6.00', 2),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('5.00'), self::topUp()))
            ->then(
                new BalanceCredited(self::gbp('5.00'), self::topUp()),
                self::settled('order-1', '4.00', 1),
                self::settled('order-2', '1.00', 1),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
                self::assertOutstanding($balance, 'order-2', '5.00');
            });
    }

    #[Test]
    public function aPartlyPaidClaimIsFinishedByTheNextCredit(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('3.00'), self::topUp()),
                self::settled('order-1', '3.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('10.00'), self::goodwill()))
            ->then(new BalanceCredited(self::gbp('10.00'), self::goodwill()), self::settled('order-1', '1.00', 2))
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '9.00'));
    }

    #[Test]
    public function aCreditInAnotherCurrencyLeavesTheClaimOpen(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(Money::of('20.00', 'EUR'), self::goodwill()))
            ->then(new BalanceCredited(Money::of('20.00', 'EUR'), self::goodwill()))
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-1', '4.00'));
    }

    #[Test]
    public function anOrdinaryApplicationLeavesTheClaimAsItWas(): void
    {
        // Only settlements come off a claim; the order's saga releases a claim when credit is
        // applied to its order any other way.
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('20.00'), self::goodwill()),
                self::claimed('order-1', '4.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(
                self::order('order-1'),
                self::gbp('2.00'),
            ))
            ->then(new BalanceAppliedToOrder(self::order('order-1'), self::gbp('2.00')))
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-1', '4.00'));
    }

    #[Test]
    public function recordingAClaimDrawsWhatTheBalanceHoldsAtOnceInTheSameWrite(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), new BalanceCredited(self::gbp('4.00'), self::goodwill()))
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('10.00'),
            ))
            ->then(self::claimed('order-1', '10.00', 1), self::settled('order-1', '4.00', 1))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '0.00');
                self::assertOutstanding($balance, 'order-1', '6.00');
            });
    }

    #[Test]
    public function aClaimTheBalanceCoversIsSettledInFullAtOnce(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), new BalanceCredited(self::gbp('20.00'), self::goodwill()))
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('4.00'),
            ))
            ->then(self::claimed('order-1', '4.00', 1), self::settled('order-1', '4.00', 1))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '16.00');
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
            });
    }

    #[Test]
    public function recordingAClaimPaysDebtThenOlderClaimsThenItself(): void
    {
        // Debt and an older claim left open while the balance was opted out, and credit on it:
        // the new claim's draw pays them in the order new credit would, and itself last.
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '2.00'),
                self::claimed('order-1', '3.00', 1),
                new BalanceCredited(self::gbp('6.00'), self::goodwill()),
                new BalanceShortfallSettlementEnabled(),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-2'),
                self::gbp('4.00'),
            ))
            ->then(
                self::claimed('order-2', '4.00', 2),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('2.00')),
                self::settled('order-1', '3.00', 1),
                self::settled('order-2', '1.00', 1),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '0.00');
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
                self::assertOutstanding($balance, 'order-2', '3.00');
                self::assertAvailable($balance, '0.00');
            });
    }

    /**
     * What the balance is settling for the customer is the chargeback debt plus what open
     * claims still have to settle, each counted once: a claim is held as its outstanding
     * amount, never as the order's receivable.
     */
    #[Test]
    public function owedIsChargebackDebtPlusWhatOpenClaimsStillHaveToSettle(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '2.00'),
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '3.00', 1),
                self::claimed('order-2', '4.00', 2),
                new BalanceCredited(self::gbp('1.00'), self::goodwill()),
                self::settled('order-2', '1.00', 1),
            )
            ->thenState(static function (CustomerBalance $balance): void {
                $gbp = Currency::of('GBP');

                self::assertTrue(self::gbp('2.00')->isEqualTo($balance->chargebackOwedIn($gbp)));
                self::assertTrue(self::gbp('6.00')->isEqualTo($balance->claimsOutstandingIn($gbp)));
                self::assertTrue(self::gbp('8.00')->isEqualTo($balance->owedIn($gbp)));
                self::assertTrue(Money::zero('EUR')->isEqualTo($balance->claimsOutstandingIn(Currency::of('EUR'))));
            });
    }

    // ----------------------------------------------------------- Write-off --

    #[Test]
    public function writingOffAClaimClosesItSoNoLaterCreditSettlesIt(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('1.00'), self::goodwill()),
                self::settled('order-1', '1.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-1'))
            ->then(new BalanceShortfallWrittenOff(self::order('order-1'), self::gbp('3.00'), self::gbp('1.00'), 'wo-1'))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
                self::assertTrue(self::gbp('0.00')->isEqualTo($balance->owedIn(Currency::of('GBP'))));
            });
    }

    #[Test]
    public function creditAfterAWriteOffStaysOnTheBalance(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallWrittenOff(self::order('order-1'), self::gbp('4.00'), self::gbp('0.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('5.00'), self::goodwill()))
            ->then(new BalanceCredited(self::gbp('5.00'), self::goodwill()))
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '5.00'));
    }

    #[Test]
    public function aRedeliveredClaimWriteOffRecordsNothing(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallWrittenOff(self::order('order-1'), self::gbp('4.00'), self::gbp('0.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-1'))
            ->thenNothingHappened();
    }

    #[Test]
    public function aClaimWrittenOffCannotBeWrittenOffAgainUnderAnotherReference(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallWrittenOff(self::order('order-1'), self::gbp('4.00'), self::gbp('0.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-2'))
            ->thenFailsWith(DomainException::class, 'Order order-1 has no open claim on this balance to write off.');
    }

    #[Test]
    public function aReleasedClaimCannotBeWrittenOff(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('4.00'),
                    self::gbp('0.00'),
                    ShortfallReleaseReason::OrderFinal,
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-1'))
            ->thenFailsWith(DomainException::class, 'has no open claim on this balance to write off');
    }

    #[Test]
    public function aClaimCreditSettledInFullCannotBeWrittenOff(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('4.00'), self::goodwill()),
                self::settled('order-1', '4.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-1'))
            ->thenFailsWith(DomainException::class, 'has no open claim on this balance to write off');
    }

    #[Test]
    public function anOrderWithNoClaimCannotBeWrittenOff(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), 'wo-1'))
            ->thenFailsWith(DomainException::class, 'Order order-1 has no open claim on this balance to write off.');
    }

    #[Test]
    public function aClaimWriteOffMustNameItsReference(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::claimed('order-1', '4.00', 1))
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffShortfall(self::order('order-1'), ''))
            ->thenFailsWith(InvalidArgumentException::class, 'must name the reference it is held under');
    }

    #[Test]
    public function aBalanceNotSettlingShortfallsDrawsWhatItHoldsAndReleasesTheClaimAtOnce(): void
    {
        // The saga read the balance as opted in, so it waits for the claim; the balance answers
        // it, draws what it holds, and holds nothing back for later credit.
        self::scenario()
            ->given(new BalanceCredited(self::gbp('3.00'), self::goodwill()))
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('4.00'),
            ))
            ->then(
                self::claimed('order-1', '4.00', 1),
                self::settled('order-1', '3.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('1.00'),
                    self::gbp('3.00'),
                    ShortfallReleaseReason::OptedOut,
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
                self::assertAvailable($balance, '0.00');
            });
    }

    #[Test]
    public function aBalanceNotSettlingShortfallsDrawsForThatOrderAlone(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '2.00'),
                self::claimed('order-1', '3.00', 1),
                new BalanceCredited(self::gbp('5.00'), self::goodwill()),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-2'),
                self::gbp('4.00'),
            ))
            ->then(
                self::claimed('order-2', '4.00', 2),
                self::settled('order-2', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-2'),
                    self::gbp('0.00'),
                    self::gbp('4.00'),
                    ShortfallReleaseReason::OptedOut,
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '2.00');
                self::assertOutstanding($balance, 'order-1', '3.00');
                self::assertAvailable($balance, '1.00');
            });
    }

    #[Test]
    public function aTopUpAfterTheClaimPaysOnlyWhatTheDrawLeft(): void
    {
        // The interleaving a separate claim and draw would allow: a top-up landing after the
        // claim. The draw was taken in the claim's own write, so the top-up pays only the rest.
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), new BalanceCredited(self::gbp('4.00'), self::goodwill()))
            ->when(static function (CustomerBalance $balance): void {
                $balance->recordShortfall(self::order('order-1'), self::gbp('10.00'));
                $balance->credit(self::gbp('10.00'), self::topUp());
            })
            ->then(
                self::claimed('order-1', '10.00', 1),
                self::settled('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('10.00'), self::topUp()),
                self::settled('order-1', '6.00', 2),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '4.00'));
    }

    #[Test]
    public function twoOrdersPlannedOnTheSameCreditAreBothClaimedCorrectly(): void
    {
        // Both sagas read £5 available and each planned to draw £4. Each claim draws from what
        // the balance holds when it lands, so neither is refused and nothing goes unclaimed.
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), new BalanceCredited(self::gbp('5.00'), self::goodwill()))
            ->when(static function (CustomerBalance $balance): void {
                $balance->recordShortfall(self::order('order-1'), self::gbp('4.00'));
                $balance->recordShortfall(self::order('order-2'), self::gbp('4.00'));
            })
            ->then(
                self::claimed('order-1', '4.00', 1),
                self::settled('order-1', '4.00', 1),
                self::claimed('order-2', '4.00', 2),
                self::settled('order-2', '1.00', 1),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->shortfallOutstandingFor(self::order('order-1'))->isNone());
                self::assertOutstanding($balance, 'order-2', '3.00');
                self::assertAvailable($balance, '0.00');
            });
    }

    #[Test]
    public function aRedeliveredClaimDrawsNothingMore(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('4.00'), self::goodwill()),
                self::claimed('order-1', '10.00', 1),
                self::settled('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('3.00'), self::goodwill()),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordShortfall(
                self::order('order-1'),
                self::gbp('10.00'),
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '3.00'));
    }

    #[Test]
    public function anApplicationToAnotherOrderLeavesTheClaimAlone(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('20.00'), self::goodwill()),
                self::claimed('order-1', '4.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(
                self::order('order-2'),
                self::gbp('2.00'),
            ))
            ->then(new BalanceAppliedToOrder(self::order('order-2'), self::gbp('2.00')))
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-1', '4.00'));
    }

    #[Test]
    public function aPaymentAfterAnApplicationIsStillNumberedFromTheFirstSettlement(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('2.00'), self::goodwill()),
                self::claimed('order-1', '10.00', 1),
                new BalanceAppliedToOrder(self::order('order-1'), self::gbp('2.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('3.00'), self::goodwill()))
            ->then(new BalanceCredited(self::gbp('3.00'), self::goodwill()), self::settled('order-1', '3.00', 1));
    }

    #[Test]
    public function aRedeliveredTopUpSettlesNothingTwice(): void
    {
        $capture = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), self::charge(), 'gw-capture-1');

        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                self::claimed('order-2', '30.00', 2),
                new BalanceCredited(self::gbp('20.00'), $capture),
                self::settled('order-1', '4.00', 1),
                self::settled('order-2', '16.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), $capture))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-2', '14.00'));
    }

    #[Test]
    public function aRedeliveredRefundCreditSettlesNothingTwice(): void
    {
        $refund = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '30.00', 1),
                new BalanceCredited(self::gbp('20.00'), $refund),
                self::settled('order-1', '20.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), $refund))
            ->thenNothingHappened();
    }

    #[Test]
    public function aSettlementSpendsOtherCreditBeforeCardCash(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('5.00'), self::goodwill()),
                self::claimed('order-1', '4.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::cash()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::cash()), self::settled('order-1', '4.00', 1))
            ->andState(static function (CustomerBalance $balance): void {
                $reserved = $balance->requestWithdrawal(
                    WithdrawalId::fromString('wd-1'),
                    self::gbp('20.00'),
                    self::charge(),
                    new ChargeRefundability(self::gbp('20.00'), self::gbp('0.00')),
                );

                self::assertTrue($reserved->isOk(), 'all of the card cash is still on the balance');
            });
    }

    #[Test]
    public function twoCreditsPayingOneClaimEachNameTheirOwnPayment(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::claimed('order-1', '10.00', 1))
            ->when(static function (CustomerBalance $balance): void {
                $balance->credit(self::gbp('3.00'), self::goodwill());
                $balance->credit(self::gbp('4.00'), self::goodwill());
            })
            ->then(
                new BalanceCredited(self::gbp('3.00'), self::goodwill()),
                self::settled('order-1', '3.00', 1),
                new BalanceCredited(self::gbp('4.00'), self::goodwill()),
                self::settled('order-1', '4.00', 2),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertOutstanding($balance, 'order-1', '3.00'));
    }

    #[Test]
    public function aRedeliveredTopUpDerivesTheSameIdentitiesAndRecordsNothing(): void
    {
        $capture = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), self::charge(), 'gw-capture-1');
        $history = [
            new BalanceShortfallSettlementEnabled(),
            self::claimed('order-1', '4.00', 1),
            self::claimed('order-2', '30.00', 2),
        ];

        // The same history and the same capture always name the same payments, so a replica
        // rebuilt from the stream agrees with the balance that recorded them.
        $first = self::replayed(...$history);
        $first->credit(self::gbp('20.00'), $capture);
        $recorded = $first->releaseEvents();

        $replica = self::replayed(...$history);
        $replica->credit(self::gbp('20.00'), $capture);

        self::assertEquals($recorded, $replica->releaseEvents());
        self::assertEquals(
            [
                new BalanceCredited(self::gbp('20.00'), $capture),
                self::settled('order-1', '4.00', 1),
                self::settled('order-2', '16.00', 1),
            ],
            $recorded,
        );

        // Delivered again to the balance that already holds it, it records nothing.
        $first->credit(self::gbp('20.00'), $capture);
        self::assertSame([], $first->releaseEvents());
    }

    // --- Chargeback debt ---------------------------------------------------

    #[Test]
    public function aCreditPaysChargebackDebtBeforeAnyClaim(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                self::owed('gw-dispute-1', '16.00'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('18.00'), self::topUp()))
            ->then(
                new BalanceCredited(self::gbp('18.00'), self::topUp()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('16.00')),
                self::settled('order-1', '2.00', 1),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '0.00');
                self::assertAvailable($balance, '0.00');
                self::assertOutstanding($balance, 'order-1', '2.00');
            });
    }

    #[Test]
    public function debtIsPaidOldestRecoveryFirstAndInPartWhenTheCreditRunsOut(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::owed('gw-dispute-1', '6.00'),
                self::owed('gw-dispute-2', '10.00'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('8.00'), self::topUp()))
            ->then(
                new BalanceCredited(self::gbp('8.00'), self::topUp()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('6.00')),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-2', self::gbp('2.00')),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '8.00'));
    }

    #[Test]
    public function debtAlreadyPaidIsNotPaidAgain(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::owed('gw-dispute-1', '6.00'),
                new BalanceCredited(self::gbp('6.00'), self::topUp()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('6.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('5.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('5.00'), self::topUp()))
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '5.00'));
    }

    #[Test]
    public function debtInAnotherCurrencyIsLeftAlone(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::owed('gw-dispute-1', '6.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(Money::of('5.00', 'EUR'), self::goodwill()))
            ->then(new BalanceCredited(Money::of('5.00', 'EUR'), self::goodwill()))
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '6.00'));
    }

    #[Test]
    public function debtStaysOwedWithoutTheOption(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '6.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::topUp()))
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '6.00'));
    }

    #[Test]
    public function onceTheDebtIsPaidTheCashCanBeWithdrawn(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::owed('gw-dispute-1', '15.00'))
            ->when(static function (CustomerBalance $balance): void {
                $balance->credit(self::gbp('50.00'), self::cash());
                $balance
                    ->requestWithdrawal(
                        WithdrawalId::fromString('wd-1'),
                        self::gbp('10.00'),
                        self::charge(),
                        new ChargeRefundability(self::gbp('50.00'), self::gbp('0.00')),
                    )
                    ->expect('the debt is paid, so the cash can leave');
            })
            ->then(
                new BalanceCredited(self::gbp('50.00'), self::cash()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('15.00')),
                new BalanceWithdrawalRequested(WithdrawalId::fromString('wd-1'), self::gbp('10.00'), self::charge()),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '25.00'));
    }

    #[Test]
    public function aWonDisputeGivesBackWhatLaterCreditPaidTowardsTheDebt(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('20.00'), self::cash()),
                new BalanceDebited(self::gbp('16.00')),
                new BalanceChargebackRecovered(self::payment(), 'gw-dispute-1', self::gbp('4.00'), self::gbp('16.00')),
                new BalanceCredited(self::gbp('10.00'), self::goodwill()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('10.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::payment(),
                'gw-dispute-1',
            ))
            ->then(
                new BalanceChargebackRecoveryRestored(
                    self::payment(),
                    'gw-dispute-1',
                    self::gbp('14.00'),
                    self::gbp('6.00'),
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertAvailable($balance, '14.00');
                self::assertOwed($balance, '0.00');
            });
    }

    #[Test]
    public function aWonDisputeGivesBackTheCardCashItsSettlementDrew(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::owed('gw-dispute-1', '15.00'),
                new BalanceCredited(self::gbp('50.00'), self::cash()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('15.00')),
                new BalanceChargebackRecoveryRestored(
                    self::payment(),
                    'gw-dispute-1',
                    self::gbp('15.00'),
                    self::gbp('0.00'),
                ),
            )
            ->when(
                static fn(CustomerBalance $balance) => $balance
                    ->requestWithdrawal(
                        WithdrawalId::fromString('wd-1'),
                        self::gbp('50.00'),
                        self::charge(),
                        new ChargeRefundability(self::gbp('50.00'), self::gbp('0.00')),
                    )
                    ->expect('the restored cash is card cash again'),
            )
            ->then(
                new BalanceWithdrawalRequested(WithdrawalId::fromString('wd-1'), self::gbp('50.00'), self::charge()),
            );
    }

    #[Test]
    public function debtPaidElsewhereIsNotCollectedAgainFromTheNextCredit(): void
    {
        // Invoiced and paid before the balance was opted in: the next top-up must not take it twice.
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static function (CustomerBalance $balance): void {
                $balance->recordOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('15.00'), 'inv-1');
                $balance->settleShortfallsFromCredit();
                $balance->credit(self::gbp('50.00'), self::cash());
                $balance
                    ->requestWithdrawal(
                        WithdrawalId::fromString('wd-1'),
                        self::gbp('10.00'),
                        self::charge(),
                        new ChargeRefundability(self::gbp('50.00'), self::gbp('0.00')),
                    )
                    ->expect('nothing is owed any more, so the cash can leave');
            })
            ->then(
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('15.00'), 'inv-1'),
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('50.00'), self::cash()),
                new BalanceWithdrawalRequested(WithdrawalId::fromString('wd-1'), self::gbp('10.00'), self::charge()),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '0.00'));
    }

    #[Test]
    public function debtPartlyPaidElsewhereLeavesTheRestForTheNextCredit(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::owed('gw-dispute-1', '15.00'))
            ->when(static function (CustomerBalance $balance): void {
                $balance->recordOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('10.00'), 'inv-1');
                $balance->credit(self::gbp('20.00'), self::goodwill());
            })
            ->then(
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('10.00'), 'inv-1'),
                new BalanceCredited(self::gbp('20.00'), self::goodwill()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('5.00')),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertAvailable($balance, '15.00'));
    }

    #[Test]
    public function moreThanIsStillOwedCannotBePaidElsewhere(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('15.01'),
                'inv-1',
            ))
            ->thenFailsWith(DomainException::class, 'more than the GBP 15.00 still owed');
    }

    #[Test]
    public function debtInAnotherCurrencyCannotBePaidElsewhere(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                Money::of('5.00', 'EUR'),
                'inv-1',
            ))
            ->thenFailsWith(DomainException::class, 'more than the EUR 0.00 still owed');
    }

    #[Test]
    public function aRestoredRecoveryOwesNothingToPayElsewhere(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackRecoveryRestored(
                    self::payment(),
                    'gw-dispute-1',
                    self::gbp('0.00'),
                    self::gbp('15.00'),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('1.00'),
                'inv-1',
            ))
            ->thenFailsWith(DomainException::class, 'still owed');
    }

    #[Test]
    public function aRecoveryNeverRecordedHasNothingToPayElsewhere(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('1.00'),
                'inv-1',
            ))
            ->thenFailsWith(DomainException::class, 'No chargeback recovery is recorded on this balance');
    }

    #[Test]
    public function aWonDisputeNamesWhatWasPaidElsewhereAndClearsOnlyWhatIsStillOwed(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                new BalanceCredited(self::gbp('4.00'), self::goodwill()),
                new BalanceChargebackRecovered(self::payment(), 'gw-dispute-1', self::gbp('4.00'), self::gbp('16.00')),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('6.00'), 'inv-1'),
                new BalanceCredited(self::gbp('3.00'), self::goodwill()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('3.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::payment(),
                'gw-dispute-1',
            ))
            ->then(
                new BalanceChargebackRecoveryRestored(
                    self::payment(),
                    'gw-dispute-1',
                    self::gbp('7.00'),
                    self::gbp('7.00'),
                    self::gbp('6.00'),
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '0.00');
                self::assertAvailable($balance, '7.00');
            });
    }

    #[Test]
    public function aRedeliveredPaymentElsewhereRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'inv-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('5.00'),
                'inv-1',
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '10.00'));
    }

    #[Test]
    public function aRedeliveredPaymentElsewhereIsNeverRefusedEvenOnceTheDebtIsGone(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('15.00'), 'inv-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('15.00'),
                'inv-1',
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aReferenceReusedForAnotherAmountIsRefused(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'inv-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('6.00'),
                'inv-1',
            ))
            ->thenFailsWith(DomainException::class, 'Reference inv-1 already cleared GBP 5.00 of this debt');
    }

    #[Test]
    public function aWriteOffReferenceReusedForAnotherAmountIsRefused(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedWrittenOff(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('4.00'),
                'wo-1',
            ))
            ->thenFailsWith(DomainException::class, 'Reference wo-1 already cleared GBP 5.00 of this debt');
    }

    #[Test]
    public function aSecondPaymentElsewhereUnderItsOwnReferenceIsRecorded(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'inv-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('5.00'),
                'inv-2',
            ))
            ->then(new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'inv-2'))
            ->andState(static fn(CustomerBalance $balance) => self::assertOwed($balance, '5.00'));
    }

    #[Test]
    public function aPaymentElsewhereUnderTheSameReferenceForAnotherRecoveryIsRecorded(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                self::owed('gw-dispute-2', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'inv-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-2',
                self::gbp('5.00'),
                'inv-1',
            ))
            ->then(new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-2', self::gbp('5.00'), 'inv-1'));
    }

    #[Test]
    public function debtClearedOutsideTheBalanceMustNameItsReference(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->recordOwedPaidElsewhere(
                self::payment(),
                'gw-dispute-1',
                self::gbp('5.00'),
                '',
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'must name the reference it is held under');
    }

    #[Test]
    public function aWriteOffMustNameItsReference(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('5.00'),
                '',
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'must name the reference it is held under');
    }

    #[Test]
    public function debtWrittenOffIsNotCollectedAgainFromTheNextCredit(): void
    {
        self::scenario()
            ->given(new BalanceShortfallSettlementEnabled(), self::owed('gw-dispute-1', '15.00'))
            ->when(static function (CustomerBalance $balance): void {
                $balance->writeOffOwed(self::payment(), 'gw-dispute-1', self::gbp('10.00'), 'wo-1');
                $balance->credit(self::gbp('20.00'), self::goodwill());
            })
            ->then(
                new BalanceChargebackOwedWrittenOff(self::payment(), 'gw-dispute-1', self::gbp('10.00'), 'wo-1'),
                new BalanceCredited(self::gbp('20.00'), self::goodwill()),
                new BalanceChargebackOwedSettled(self::payment(), 'gw-dispute-1', self::gbp('5.00')),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '0.00');
                self::assertAvailable($balance, '15.00');
            });
    }

    #[Test]
    public function aRedeliveredWriteOffRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedWrittenOff(self::payment(), 'gw-dispute-1', self::gbp('15.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('15.00'),
                'wo-1',
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aWriteOffUnderAPaymentsReferenceIsADifferentFact(): void
    {
        self::scenario()
            ->given(
                self::owed('gw-dispute-1', '15.00'),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'ref-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('5.00'),
                'ref-1',
            ))
            ->then(new BalanceChargebackOwedWrittenOff(self::payment(), 'gw-dispute-1', self::gbp('5.00'), 'ref-1'));
    }

    #[Test]
    public function moreThanIsStillOwedCannotBeWrittenOff(): void
    {
        self::scenario()
            ->given(self::owed('gw-dispute-1', '15.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('15.01'),
                'wo-1',
            ))
            ->thenFailsWith(DomainException::class, 'more than the GBP 15.00 still owed');
    }

    #[Test]
    public function aRecoveryNeverRecordedHasNothingToWriteOff(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->writeOffOwed(
                self::payment(),
                'gw-dispute-1',
                self::gbp('1.00'),
                'wo-1',
            ))
            ->thenFailsWith(DomainException::class, 'No chargeback recovery is recorded on this balance');
    }

    #[Test]
    public function aWonDisputeNamesWhatWasWrittenOffApartFromWhatWasPaid(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('4.00'), self::goodwill()),
                new BalanceChargebackRecovered(self::payment(), 'gw-dispute-1', self::gbp('4.00'), self::gbp('16.00')),
                new BalanceChargebackOwedPaidElsewhere(self::payment(), 'gw-dispute-1', self::gbp('6.00'), 'inv-1'),
                new BalanceChargebackOwedWrittenOff(self::payment(), 'gw-dispute-1', self::gbp('3.00'), 'wo-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::payment(),
                'gw-dispute-1',
            ))
            ->then(
                new BalanceChargebackRecoveryRestored(
                    self::payment(),
                    'gw-dispute-1',
                    self::gbp('4.00'),
                    self::gbp('7.00'),
                    self::gbp('6.00'),
                    self::gbp('3.00'),
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertOwed($balance, '0.00');
                self::assertAvailable($balance, '4.00');
            });
    }

    // --- Releasing claims ------------------------------------------------

    #[Test]
    public function releasingAnOpenClaimGivesUpWhatIsLeftOfIt(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('3.00'), self::topUp()),
                self::settled('order-1', '3.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->releaseShortfall(
                self::order('order-1'),
                ShortfallReleaseReason::PaidElsewhere,
            ))
            ->then(
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('1.00'),
                    self::gbp('3.00'),
                    ShortfallReleaseReason::PaidElsewhere,
                ),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertTrue(
                $balance->shortfallOutstandingFor(self::order('order-1'))->isNone(),
            ));
    }

    #[Test]
    public function aReleasedClaimIsNotSettledByLaterCredit(): void
    {
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('4.00'),
                    self::gbp('0.00'),
                    ShortfallReleaseReason::PaidElsewhere,
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), self::topUp()))
            ->then(new BalanceCredited(self::gbp('20.00'), self::topUp()));
    }

    #[Test]
    public function releasingAClaimTwiceRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::claimed('order-1', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('4.00'),
                    self::gbp('0.00'),
                    ShortfallReleaseReason::PaidElsewhere,
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->releaseShortfall(
                self::order('order-1'),
                ShortfallReleaseReason::PaidElsewhere,
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function releasingAClaimAlreadySettledAnswersWithNothingLeftAndWhatSettledIt(): void
    {
        // Whoever asked for the release always hears back, so a saga that missed a settlement
        // learns how much settling money it must still see instead of waiting for ever.
        self::scenario()
            ->given(
                new BalanceShortfallSettlementEnabled(),
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('4.00'), self::topUp()),
                self::settled('order-1', '4.00', 1),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->releaseShortfall(
                self::order('order-1'),
                ShortfallReleaseReason::PaidElsewhere,
            ))
            ->then(
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('0.00'),
                    self::gbp('4.00'),
                    ShortfallReleaseReason::PaidElsewhere,
                ),
            );
    }

    #[Test]
    public function anApplicationByHandCannotUseASettlementsIdentity(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), self::goodwill()))
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(
                self::order('order-1'),
                self::gbp('2.00'),
                'shortfall:order-1:1',
            ))
            ->thenFailsWith(
                DomainException::class,
                'prefix is reserved for the payments a balance makes towards a claim',
            );
    }

    #[Test]
    public function aClaimSettledThenReleasedIsReleasedOnce(): void
    {
        self::scenario()
            ->given(
                self::claimed('order-1', '4.00', 1),
                new BalanceCredited(self::gbp('4.00'), self::topUp()),
                self::settled('order-1', '4.00', 1),
                new BalanceShortfallReleased(
                    self::order('order-1'),
                    self::gbp('0.00'),
                    self::gbp('4.00'),
                    ShortfallReleaseReason::PaidElsewhere,
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->releaseShortfall(
                self::order('order-1'),
                ShortfallReleaseReason::PaidElsewhere,
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function releasingAnOrderWithNoClaimRecordsNothing(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->releaseShortfall(
                self::order('order-1'),
                ShortfallReleaseReason::PaidElsewhere,
            ))
            ->thenNothingHappened();
    }

    // --- Replay ----------------------------------------------------------

    #[Test]
    public function claimsRebuildFromTheStreamInTheOrderTheyWereRecorded(): void
    {
        $messages = new InMemoryMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(CustomerBalance::class, $messages);
        $id = CustomerBalanceId::fromString('bal-1');

        $balance = CustomerBalance::open($id);
        $balance->settleShortfallsFromCredit();
        $balance->recordShortfall(self::order('order-1'), self::gbp('4.00'));
        $balance->recordShortfall(self::order('order-2'), self::gbp('6.00'));
        $balance->credit(self::gbp('5.00'), self::topUp());
        $repository->persist($balance);

        $reloaded = $repository->retrieve($id);
        $reloaded->recordShortfall(self::order('order-3'), self::gbp('2.00'));
        $reloaded->credit(self::gbp('8.00'), self::topUp());
        $recorded = $reloaded->releaseEvents();

        self::assertEquals(
            [
                self::claimed('order-3', '2.00', 3),
                new BalanceCredited(self::gbp('8.00'), self::topUp()),
                self::settled('order-2', '5.00', 2),
                self::settled('order-3', '2.00', 1),
            ],
            $recorded,
        );
    }

    // --- Helpers ---------------------------------------------------------

    /**
     * @return AggregateScenario<CustomerBalance>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(CustomerBalance::class, CustomerBalanceId::fromString('bal-1'));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function order(string $id): OrderId
    {
        return OrderId::fromString($id);
    }

    private static function payment(): PaymentId
    {
        return PaymentId::fromString('payment-1');
    }

    private static function charge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    private static function topUp(): CreditOrigin
    {
        return CreditOrigin::of(CreditSource::Prepayment);
    }

    private static function cash(): CreditOrigin
    {
        return CreditOrigin::prepaymentFor(PaymentId::fromString('payment-2'), self::charge());
    }

    private static function goodwill(): CreditOrigin
    {
        return CreditOrigin::of(CreditSource::Goodwill);
    }

    /**
     * @param positive-int $sequence
     */
    private static function claimed(string $order, string $amount, int $sequence): BalanceShortfallRecorded
    {
        return new BalanceShortfallRecorded(self::order($order), self::gbp($amount), $sequence);
    }

    private static function replayed(object ...$events): CustomerBalance
    {
        $id = CustomerBalanceId::fromString('bal-1');
        $messages = new InMemoryMessageRepository();
        $messages->persist(...Vec\map_with_key(
            Vec\values($events),
            static fn(int $version, object $event): Message => new Message($event, [
                Header::AGGREGATE_ROOT_ID => $id,
                Header::AGGREGATE_ROOT_VERSION => $version + 1,
            ]),
        ));

        return new EventSourcedAggregateRootRepository(CustomerBalance::class, $messages)->retrieve($id);
    }

    /**
     * The `$n`th payment towards an order's claim, under the identity the balance derives for it.
     *
     * @param positive-int $n
     */
    private static function settled(string $order, string $amount, int $n): BalanceAppliedToOrder
    {
        return new BalanceAppliedToOrder(self::order($order), self::gbp($amount), "shortfall:{$order}:{$n}", true);
    }

    /**
     * @param non-empty-string $dispute
     */
    private static function owed(string $dispute, string $amount): BalanceChargebackRecovered
    {
        return new BalanceChargebackRecovered(self::payment(), $dispute, self::gbp('0.00'), self::gbp($amount));
    }

    private static function assertAvailable(CustomerBalance $balance, string $amount): void
    {
        $available = $balance->internalAvailableIn(Currency::of('GBP'));

        self::assertTrue(
            self::gbp($amount)->isEqualTo($available),
            "Expected GBP {$amount} available, not {$available}.",
        );
    }

    /** What chargebacks left owed, apart from open claims. */
    private static function assertOwed(CustomerBalance $balance, string $amount): void
    {
        $owed = $balance->chargebackOwedIn(Currency::of('GBP'));

        self::assertTrue(self::gbp($amount)->isEqualTo($owed), "Expected GBP {$amount} owed, not {$owed}.");
    }

    private static function assertOutstanding(CustomerBalance $balance, string $order, string $amount): void
    {
        $outstanding = $balance->shortfallOutstandingFor(self::order($order))->expect("{$order} has an open claim");

        self::assertTrue(
            self::gbp($amount)->isEqualTo($outstanding),
            "Expected GBP {$amount} outstanding on {$order}.",
        );
    }
}
