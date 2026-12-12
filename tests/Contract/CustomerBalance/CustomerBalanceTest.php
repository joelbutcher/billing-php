<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\CustomerBalance;

use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayApplicationIngested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceMirrorDiscrepancyDetected;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class CustomerBalanceTest extends TestCase
{
    /**
     * `open()` records nothing — it only names the stream — so a scenario with no
     * `given()` events is exactly a freshly opened balance.
     *
     * @return AggregateScenario<CustomerBalance>
     */
    private static function scenario(string $id = 'bal-1'): AggregateScenario
    {
        return AggregateScenario::for(CustomerBalance::class, CustomerBalanceId::fromString($id));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function eur(string $amount): Money
    {
        return Money::of($amount, 'EUR');
    }

    private static function balance(string $id = 'bal-1'): CustomerBalance
    {
        return CustomerBalance::open(CustomerBalanceId::fromString($id));
    }

    private static function order(string $id = 'order-1'): OrderId
    {
        return OrderId::fromString($id);
    }

    private static function customer(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1');
    }

    private static function charge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('billing'), 'charge', 'chg_1');
    }

    private static function invoice(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'invoice', 'in_1');
    }

    /**
     * Compared with `isEqualTo()` rather than by value object identity, so a
     * holding is judged on its amount and not on the scale the arithmetic
     * happened to leave behind.
     */
    private static function assertInternal(CustomerBalance $balance, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($balance->internalAvailableIn($expected->getCurrency())),
            "Expected an internal balance of {$expected}.",
        );
    }

    private static function assertMirror(CustomerBalance $balance, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($balance->gatewayMirrorIn($expected->getCurrency())),
            "Expected a gateway mirror of {$expected}.",
        );
    }

    // --- Staged acceptance scenarios --------------------------------------

    #[Test]
    public function aCreditRaisesTheBalance(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->credit(
                self::gbp('20.00'),
                CreditOrigin::of(CreditSource::Goodwill),
            ))
            ->then(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function applyingBalanceToAnOrderDebitsBalanceFirst(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static function (CustomerBalance $balance): void {
                $applied = $balance->applyToOrder(self::order(), self::gbp('30.00'));

                self::assertTrue($applied->isOk());
                self::assertTrue(self::gbp('30.00')->isEqualTo($applied->unwrap()));
            })
            ->then(new BalanceAppliedToOrder(self::order(), self::gbp('30.00')))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function anApplicationExceedingTheAvailableBalanceIsRejectedAsInsufficient(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static function (CustomerBalance $balance): void {
                $rejected = $balance->applyToOrder(self::order(), self::gbp('30.00'));

                self::assertTrue($rejected->isErr());
                self::assertSame(BalanceRejectionReason::InsufficientBalance, $rejected->unwrapErr()->reason);
            })
            ->thenNothingHappened()
            // The balance is untouched — a rejection never leaves a negative balance.
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function subBalancesAreCurrencyScopedAndIndependent(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(
                self::eur('15.00'),
                CreditOrigin::of(CreditSource::Overpayment),
            ))
            ->then(new BalanceCredited(self::eur('15.00'), CreditOrigin::of(CreditSource::Overpayment)))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('20.00'));
                self::assertInternal($balance, self::eur('15.00'));
            });
    }

    #[Test]
    public function anApplicationCannotDrawOnAnotherCurrencysBalance(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static function (CustomerBalance $balance): void {
                $rejected = $balance->applyToOrder(self::order(), self::eur('5.00'));

                self::assertTrue($rejected->isErr());
                self::assertSame(BalanceRejectionReason::InsufficientBalance, $rejected->unwrapErr()->reason);
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function refundToBalanceCreditsWithoutTouchingAGatewayAndNamesTheRefundItSettles(): void
    {
        // The cumulative-refund cap lives on the Refund aggregate, so a refund credit
        // that named no refund would have passed no cap. There is no way to construct one.
        $origin = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('12.00'), $origin))
            // then() pins the whole buffer by value, so the named refund inside the
            // origin is part of what is proven here.
            ->then(new BalanceCredited(self::gbp('12.00'), $origin))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('12.00'));
                // No gateway was commanded, so the mirror never moved.
                self::assertMirror($balance, self::gbp('0.00'));
            });
    }

    #[Test]
    public function aGatewayHeldBalanceMirrorsAnIngestedApplicationWithoutCommandingTheGateway(): void
    {
        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->ingestGatewayApplication(
                self::gbp('25.00'),
                self::invoice(),
                'evt_1',
            ))
            // Only the ingested fact — the well-covered application raises no discrepancy.
            ->then(new BalanceGatewayApplicationIngested(self::gbp('25.00'), self::invoice(), 'evt_1'))
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('15.00')));
    }

    #[Test]
    public function pushingAGatewayCreditRaisesTheMirrorAndEmitsTheFact(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->pushGatewayCredit(
                self::gbp('40.00'),
                CreditOrigin::of(CreditSource::Overpayment),
                self::customer(),
            ))
            ->then(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('40.00')));
    }

    #[Test]
    public function aMirrorDivergenceIsDetectedOnReconciliation(): void
    {
        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->reconcileMirror(self::gbp('35.00')))
            ->then(new BalanceMirrorDiscrepancyDetected(self::gbp('35.00'), self::gbp('40.00')))
            // A pure audit fact: detection does not correct the mirror.
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('40.00')));
    }

    #[Test]
    public function internalAndGatewayHoldingsArePartitionedAndDoNotShareFunds(): void
    {
        // Hybrid: the customer has both internal credit and a gateway-held mirror. Two
        // applications in sequence, so this stays in the direct style — the second draws
        // on what the first left behind.
        $balance = self::balance();
        $balance->credit(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill));
        $balance->pushGatewayCredit(self::gbp('40.00'), CreditOrigin::of(CreditSource::Overpayment), self::customer());
        $balance->releaseEvents();

        // An application draws ONLY on internal credit — it never consumes mirrored funds,
        // so 30.00 is rejected even though internal + mirror together hold 60.00.
        $rejected = $balance->applyToOrder(self::order(), self::gbp('30.00'));
        self::assertTrue($rejected->isErr());
        self::assertSame(BalanceRejectionReason::InsufficientBalance, $rejected->unwrapErr()->reason);

        // Internal-first: 20.00 applies from internal credit, leaving the mirror untouched.
        $applied = $balance->applyToOrder(self::order(), self::gbp('20.00'));
        self::assertTrue($applied->isOk());
        self::assertInternal($balance, self::gbp('0.00'));
        self::assertMirror($balance, self::gbp('40.00'));
    }

    #[Test]
    public function reconciliationComparesOnlyAgainstTheGatewayMirrorNotInternalCredit(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            // Gateway reports 40.00 — it agrees with the mirror despite 20.00 of internal credit,
            // so no discrepancy is raised.
            ->when(static fn(CustomerBalance $balance) => $balance->reconcileMirror(self::gbp('40.00')))
            ->thenNothingHappened();
    }

    // --- Invariants -------------------------------------------------------

    #[Test]
    public function reconciliationEmitsNothingWhenTheMirrorAgreesWithTheGateway(): void
    {
        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->reconcileMirror(self::gbp('40.00')))
            ->thenNothingHappened();
    }

    #[Test]
    public function anIngestedApplicationExceedingAStaleMirrorIsRecordedAndFlaggedNeverRejected(): void
    {
        // The gateway is authoritative: an ingested application is an external fact that must
        // always be recorded (never dropped), even when it exceeds our stale, low mirror.
        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('20.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->ingestGatewayApplication(
                self::gbp('30.00'),
                self::invoice(),
                'evt_1',
            ))
            // The external fact is recorded AND the drift is flagged for reconciliation, in that
            // order. The application evidences the gateway held at least 30.00; our mirror only
            // showed 20.00.
            ->then(
                new BalanceGatewayApplicationIngested(self::gbp('30.00'), self::invoice(), 'evt_1'),
                new BalanceMirrorDiscrepancyDetected(self::gbp('30.00'), self::gbp('20.00')),
            )
            // The mirror is clamped at zero — never negative.
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('0.00')));
    }

    #[Test]
    public function reversingAnApplicationRestoresTheBalance(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->reverseApplication(
                self::order(),
                self::gbp('30.00'),
            ))
            ->then(new BalanceApplicationReversed(self::order(), self::gbp('30.00')))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('50.00')));
    }

    #[Test]
    public function applicationsAndReversalsAreTrackedPerOrderAndCurrency(): void
    {
        // An order funded in two currencies must not collide in the applied-amount bookkeeping.
        // A three-step narrative with an intermediate state assertion, so this stays in the
        // direct style rather than being flattened into one interaction.
        $balance = self::balance();
        $balance->credit(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill));
        $balance->credit(self::eur('50.00'), CreditOrigin::of(CreditSource::Overpayment));

        $gbp = $balance->applyToOrder(self::order(), self::gbp('30.00'));
        $eur = $balance->applyToOrder(self::order(), self::eur('40.00'));

        self::assertTrue($gbp->isOk());
        self::assertTrue($eur->isOk());
        self::assertInternal($balance, self::gbp('20.00'));
        self::assertInternal($balance, self::eur('10.00'));

        // Reversing the EUR application restores only the EUR balance.
        $balance->reverseApplication(self::order(), self::eur('40.00'));

        self::assertInternal($balance, self::eur('50.00'));
        self::assertInternal($balance, self::gbp('20.00'));
    }

    #[Test]
    public function aReversalCannotExceedWhatWasAppliedInThatCurrency(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->reverseApplication(
                self::order(),
                self::gbp('30.01'),
            ))
            ->thenFailsWith(DomainException::class)
            // The refusal recorded nothing and moved nothing.
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function aDebitLowersTheBalanceAndEmitsTheFact(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static fn(CustomerBalance $balance) => $balance->debit(self::gbp('5.00')))
            ->then(new BalanceDebited(self::gbp('5.00')))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('15.00')));
    }

    #[Test]
    public function aDebitExceedingTheBalanceIsAnInvariantViolation(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static fn(CustomerBalance $balance) => $balance->debit(self::gbp('20.01')))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function aChargeDebitLowersTheBalanceAndNamesTheCharge(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)))
            ->when(static function (CustomerBalance $balance): void {
                $debited = $balance->debitFor(self::charge(), self::gbp('4.00'));

                self::assertTrue(self::gbp('4.00')->isEqualTo($debited->expect('the balance covers the charge')));
            })
            ->then(new BalanceDebited(self::gbp('4.00'), Some(self::charge())))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('16.00')));
    }

    #[Test]
    public function aChargeDebitBeyondTheBalanceIsRejectedAndRecordsNothing(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('3.00'), CreditOrigin::of(CreditSource::Prepayment)))
            ->when(static function (CustomerBalance $balance): void {
                $rejected = $balance->debitFor(self::charge(), self::gbp('4.00'));

                self::assertTrue($rejected->isErr());
                self::assertSame(BalanceRejectionReason::InsufficientBalance, $rejected->unwrapErr()->reason);
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('3.00')));
    }

    #[Test]
    public function aRedeliveredChargeDebitIsAcceptedWithoutDebitingTwice(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('4.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceDebited(self::gbp('4.00'), Some(self::charge())),
            )
            ->when(static function (CustomerBalance $balance): void {
                $redelivered = $balance->debitFor(self::charge(), self::gbp('4.00'));

                self::assertTrue(self::gbp('4.00')->isEqualTo($redelivered->expect('a redelivery is accepted')));
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('0.00')));
    }

    #[Test]
    public function aChargeDebitedAgainForADifferentAmountIsRefused(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceDebited(self::gbp('4.00'), Some(self::charge())),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->debitFor(self::charge(), self::gbp('5.00')))
            ->thenFailsWith(DomainException::class, 'already debited');
    }

    #[Test]
    public function differentChargesAreEachDebited(): void
    {
        $other = new ExternalRef(Provider::fromString('billing'), 'charge', 'chg_2');

        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceDebited(self::gbp('4.00'), Some(self::charge())),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->debitFor($other, self::gbp('4.00')))
            ->then(new BalanceDebited(self::gbp('4.00'), Some($other)))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('12.00')));
    }

    #[Test]
    public function aChargeIsKnownByItsProviderTypeAndIdTogether(): void
    {
        $sameIdOtherType = new ExternalRef(Provider::fromString('billing'), 'invoice', 'chg_1');
        $sameIdOtherProvider = new ExternalRef(Provider::fromString('other'), 'charge', 'chg_1');

        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceDebited(self::gbp('4.00'), Some(self::charge())),
            )
            ->when(static function (CustomerBalance $balance) use ($sameIdOtherType, $sameIdOtherProvider): void {
                $balance->debitFor($sameIdOtherType, self::gbp('5.00'))->expect('another type is another charge');
                $balance
                    ->debitFor($sameIdOtherProvider, self::gbp('6.00'))
                    ->expect('another provider is another charge');
            })
            ->then(
                new BalanceDebited(self::gbp('5.00'), Some($sameIdOtherType)),
                new BalanceDebited(self::gbp('6.00'), Some($sameIdOtherProvider)),
            );
    }

    #[Test]
    public function aPlainDebitDoesNotMarkAnyChargeAsDebited(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Prepayment)),
                new BalanceDebited(self::gbp('4.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->debitFor(self::charge(), self::gbp('4.00')))
            ->then(new BalanceDebited(self::gbp('4.00'), Some(self::charge())));
    }

    #[Test]
    public function aRedeliveredRefundCreditIsAppliedOnlyOnce(): void
    {
        // Dispatch is at-least-once, so `billing.refund.requested` can arrive twice for the same refund.
        // A second `credit()` naming a refund already credited must be a no-op — not a refusal —
        // or a redelivery would either duplicate the money or wedge a message consumer on a throw.
        $origin = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::scenario()
            ->given(new BalanceCredited(self::gbp('12.00'), $origin))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('12.00'), $origin))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('12.00')));
    }

    #[Test]
    public function aSecondGoodwillCreditIsNotDeduplicated(): void
    {
        // Only a refund-to-balance credit names something durable enough to dedupe against. A
        // goodwill credit names no refund, so two of them are two legitimate credits.
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(
                self::gbp('20.00'),
                CreditOrigin::of(CreditSource::Goodwill),
            ))
            ->then(new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('40.00')));
    }

    #[Test]
    public function creditingTwoDifferentRefundsAppliesBoth(): void
    {
        // The dedupe key is the refund id, not "any refund_to_balance credit" — a second,
        // genuinely different refund onto the same balance must still land.
        self::scenario()
            ->given(
                new BalanceCredited(
                    self::gbp('12.00'),
                    CreditOrigin::refundToBalance(RefundId::fromString('refund-1')),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(
                self::gbp('8.00'),
                CreditOrigin::refundToBalance(RefundId::fromString('refund-2')),
            ))
            ->then(
                new BalanceCredited(self::gbp('8.00'), CreditOrigin::refundToBalance(RefundId::fromString('refund-2'))),
            )
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function aRedeliveredCaptureIsCreditedOnlyOnce(): void
    {
        // A redelivered billing.payment.captured names the same gateway event. Crediting it again
        // would hand the customer the top-up twice, and refusing would wedge the consumer.
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1');

        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), $origin))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), $origin))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function anotherCaptureOnTheSamePaymentStillCredits(): void
    {
        $second = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_2');

        self::scenario()
            ->given(
                new BalanceCredited(
                    self::gbp('20.00'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1'),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('5.00'), $second))
            ->then(new BalanceCredited(self::gbp('5.00'), $second))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('25.00')));
    }

    #[Test]
    public function theSameEventIdOnAnotherPaymentIsAnotherCapture(): void
    {
        $other = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-2'), null, 'evt_capture_1');

        self::scenario()
            ->given(
                new BalanceCredited(
                    self::gbp('20.00'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1'),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('5.00'), $other))
            ->then(new BalanceCredited(self::gbp('5.00'), $other));
    }

    #[Test]
    public function aPrepaymentThatNamesNoCaptureIsNotDeduplicated(): void
    {
        // Without a capture there is nothing durable to recognise a redelivery by.
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'));

        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), $origin))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), $origin))
            ->then(new BalanceCredited(self::gbp('20.00'), $origin));
    }

    #[Test]
    public function aRedeliveredApplicationIsAnsweredWithoutApplyingTwice(): void
    {
        // The balance has since been spent, so applying again would be refused. A
        // redelivery is still answered Ok, so the consumer moves on rather than wedging.
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('30.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00'), 'draw-1'),
            )
            ->when(static function (CustomerBalance $balance): void {
                $redelivered = $balance->applyToOrder(self::order(), self::gbp('30.00'), 'draw-1');

                self::assertTrue(self::gbp('30.00')->isEqualTo($redelivered->expect('a redelivery is accepted')));
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('0.00')));
    }

    #[Test]
    public function aRedeliveryForAnotherAmountIsAnsweredWithTheAmountFirstApplied(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00'), 'draw-1'),
            )
            ->when(static function (CustomerBalance $balance): void {
                $redelivered = $balance->applyToOrder(self::order(), self::gbp('10.00'), 'draw-1');

                self::assertTrue(self::gbp('30.00')->isEqualTo($redelivered->expect('a redelivery is accepted')));
            })
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function anIdentityAlreadyAppliedToAnotherOrderIsRefused(): void
    {
        // A redelivery always names the same order, so another order means the identity was
        // reused. Answering Ok would report the second order funded when nothing was applied.
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00'), 'draw-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(
                self::order('order-2'),
                self::gbp('10.00'),
                'draw-1',
            ))
            ->thenFailsWith(DomainException::class, 'already made to order order-1');
    }

    #[Test]
    public function twoApplicationsToOneOrderAreBothApplied(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00'), 'draw-1'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(
                self::order(),
                self::gbp('15.00'),
                'draw-2',
            ))
            ->then(new BalanceAppliedToOrder(self::order(), self::gbp('15.00'), 'draw-2'))
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('5.00')));
    }

    #[Test]
    public function anApplicationThatNamesNothingIsAppliedEachTime(): void
    {
        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('20.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(self::order(), self::gbp('20.00')))
            ->then(new BalanceAppliedToOrder(self::order(), self::gbp('20.00')));
    }

    #[Test]
    public function aRejectedApplicationLeavesItsIdentityFreeToApplyLater(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('10.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static function (CustomerBalance $balance): void {
                self::assertTrue($balance->applyToOrder(self::order(), self::gbp('30.00'), 'draw-1')->isErr());

                $balance->credit(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill));

                self::assertTrue($balance->applyToOrder(self::order(), self::gbp('30.00'), 'draw-1')->isOk());
            })
            ->then(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::of(CreditSource::Goodwill)),
                new BalanceAppliedToOrder(self::order(), self::gbp('30.00'), 'draw-1'),
            );
    }

    #[Test]
    public function anApplicationNamedByAnEmptyIdentityIsRefused(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('10.00'), CreditOrigin::of(CreditSource::Goodwill)))
            ->when(static fn(CustomerBalance $balance) => $balance->applyToOrder(self::order(), self::gbp('5.00'), ''))
            ->thenFailsWith(InvalidArgumentException::class, 'non-empty identity');
    }

    #[Test]
    public function aRedeliveredGatewayCreditPushIsRecordedOnlyOnce(): void
    {
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1');

        self::scenario()
            ->given(new BalanceGatewayCreditPushed(self::gbp('40.00'), $origin, self::customer()))
            ->when(static fn(CustomerBalance $balance) => $balance->pushGatewayCredit(
                self::gbp('40.00'),
                $origin,
                self::customer(),
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('40.00')));
    }

    #[Test]
    public function aRedeliveredRefundPushIsRecordedOnlyOnce(): void
    {
        $origin = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::scenario()
            ->given(new BalanceGatewayCreditPushed(self::gbp('12.00'), $origin, self::customer()))
            ->when(static fn(CustomerBalance $balance) => $balance->pushGatewayCredit(
                self::gbp('12.00'),
                $origin,
                self::customer(),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function anotherCapturePushedToTheGatewayIsRecorded(): void
    {
        $second = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_2');

        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1'),
                    self::customer(),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->pushGatewayCredit(
                self::gbp('5.00'),
                $second,
                self::customer(),
            ))
            ->then(new BalanceGatewayCreditPushed(self::gbp('5.00'), $second, self::customer()));
    }

    #[Test]
    public function aCaptureCreditedInternallyCanStillBePushedToTheGateway(): void
    {
        // The two compartments keep separate records: a credit to one is not a push to the other.
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1');

        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), $origin))
            ->when(static fn(CustomerBalance $balance) => $balance->pushGatewayCredit(
                self::gbp('20.00'),
                $origin,
                self::customer(),
            ))
            ->then(new BalanceGatewayCreditPushed(self::gbp('20.00'), $origin, self::customer()));
    }

    #[Test]
    public function aGatewayPushDoesNotStopTheSameCaptureBeingCreditedInternally(): void
    {
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1');

        self::scenario()
            ->given(new BalanceGatewayCreditPushed(self::gbp('20.00'), $origin, self::customer()))
            ->when(static fn(CustomerBalance $balance) => $balance->credit(self::gbp('20.00'), $origin))
            ->then(new BalanceCredited(self::gbp('20.00'), $origin));
    }

    #[Test]
    public function aRedeliveredGatewayApplicationIsIngestedOnlyOnce(): void
    {
        self::scenario()
            ->given(
                new BalanceGatewayCreditPushed(
                    self::gbp('40.00'),
                    CreditOrigin::of(CreditSource::Overpayment),
                    self::customer(),
                ),
                new BalanceGatewayApplicationIngested(self::gbp('25.00'), self::invoice(), 'evt_1'),
            )
            // Redelivery of the same gateway event id records nothing.
            ->when(static fn(CustomerBalance $balance) => $balance->ingestGatewayApplication(
                self::gbp('25.00'),
                self::invoice(),
                'evt_1',
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertMirror($balance, self::gbp('15.00')));
    }

    #[Test]
    public function availableBalancesInAnUntouchedCurrencyAreZero(): void
    {
        $balance = self::balance();

        self::assertInternal($balance, self::gbp('0.00'));
        self::assertMirror($balance, self::gbp('0.00'));
    }

    // --- Persistence ------------------------------------------------------

    #[Test]
    public function balancesRebuildFromTheirPersistedStream(): void
    {
        /** @var EventSourcedAggregateRootRepository<CustomerBalance> $repository */
        $repository = new EventSourcedAggregateRootRepository(CustomerBalance::class, new InMemoryMessageRepository());

        $id = CustomerBalanceId::fromString('bal-persist');
        $balance = CustomerBalance::open($id);
        $balance->credit(self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill));
        $balance->credit(self::eur('15.00'), CreditOrigin::of(CreditSource::Overpayment));
        $balance->pushGatewayCredit(self::gbp('40.00'), CreditOrigin::of(CreditSource::Overpayment), self::customer());
        $balance->applyToOrder(self::order(), self::gbp('30.00'));
        $repository->persist($balance);

        $reloaded = $repository->retrieve($id);

        self::assertInternal($reloaded, self::gbp('20.00'));
        self::assertInternal($reloaded, self::eur('15.00'));
        self::assertMirror($reloaded, self::gbp('40.00'));
    }

    // --- Chargeback recovery ---------------------------------------------

    private static function topUp(): PaymentId
    {
        return PaymentId::fromString('payment-1');
    }

    private static function assertOwed(CustomerBalance $balance, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($balance->owedIn($expected->getCurrency())),
            "Expected the customer to owe {$expected}.",
        );
    }

    /** A top-up credited as its handler should: naming its payment and its charge, so it is cash. */
    private static function prepaid(string $amount): BalanceCredited
    {
        return new BalanceCredited(self::gbp($amount), CreditOrigin::prepaymentFor(self::topUp(), self::charge()));
    }

    #[Test]
    public function aChargebackTheBalanceCoversIsRecoveredInFull(): void
    {
        self::scenario()
            ->given(self::prepaid('20.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('20.00'), self::gbp('0.00')))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('0.00'));
                self::assertOwed($balance, self::gbp('0.00'));
            });
    }

    #[Test]
    public function aChargebackOnASpentTopUpLeavesTheShortfallOwedAndNeverANegativeBalance(): void
    {
        self::scenario()
            ->given(self::prepaid('20.00'), new BalanceDebited(self::gbp('16.00')))
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('4.00'), self::gbp('16.00')))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('0.00'));
                self::assertOwed($balance, self::gbp('16.00'));
            });
    }

    /**
     * Credit you granted is not money the customer paid in, so a chargeback takes back only
     * the card cash the balance holds, as a withdrawal would; the rest is owed.
     */
    #[Test]
    public function aChargebackNeverTakesBackGoodwillCredit(): void
    {
        self::scenario()
            ->given(
                self::prepaid('5.00'),
                new BalanceCredited(self::gbp('15.00'), CreditOrigin::of(CreditSource::Goodwill)),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('5.00'), self::gbp('15.00')))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('15.00'));
                self::assertOwed($balance, self::gbp('15.00'));
            });
    }

    /** A top-up credited without its charge is not cash, so nothing of it is taken back. */
    #[Test]
    public function aTopUpCreditedWithoutItsChargeIsNotRecovered(): void
    {
        self::scenario()
            ->given(new BalanceCredited(self::gbp('20.00'), CreditOrigin::prepaymentFor(self::topUp())))
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('0.00'), self::gbp('20.00')),
            );
    }

    /**
     * A top-up credited without its charge paid in no card cash, so its chargeback takes back
     * nothing, not even another top-up's cash: the whole claim is owed, and the other top-up's
     * cash stays withdrawable.
     */
    #[Test]
    public function aChargebackOnATopUpWithoutItsChargeLeavesOtherTopUpsCashAlone(): void
    {
        $other = PaymentId::fromString('payment-2');

        self::scenario()
            ->given(
                new BalanceCredited(self::gbp('20.00'), CreditOrigin::prepaymentFor(self::topUp())),
                new BalanceCredited(self::gbp('5.00'), CreditOrigin::prepaymentFor($other, self::charge())),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('0.00'), self::gbp('20.00')))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('25.00'));
                self::assertOwed($balance, self::gbp('20.00'));
            });
    }

    #[Test]
    public function aChargebackOnAnEmptyBalanceIsOwedInFull(): void
    {
        self::scenario()
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('0.00'), self::gbp('20.00')))
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('0.00'));
                self::assertOwed($balance, self::gbp('20.00'));
            });
    }

    #[Test]
    public function aRedeliveredRecoveryRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::prepaid('20.00'),
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('20.00'), self::gbp('0.00')),
                self::prepaid('20.00'),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('20.00'),
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function aSecondClaimOnTheSamePaymentIsRecoveredOnItsOwn(): void
    {
        self::scenario()
            ->given(
                self::prepaid('20.00'),
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('5.00'), self::gbp('0.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-2',
                self::gbp('5.00'),
            ))
            ->then(new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-2', self::gbp('5.00'), self::gbp('0.00')));
    }

    #[Test]
    public function aNonPositiveClaimIsRefusedAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::prepaid('20.00'))
            ->when(static fn(CustomerBalance $balance) => $balance->recoverChargeback(
                self::topUp(),
                'gw-dispute-1',
                self::gbp('0.00'),
            ))
            ->thenFailsWith(DomainException::class, 'A chargeback claim must be strictly positive.')
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function aWonDisputeGivesBackWhatWasRecoveredAndClearsWhatWasOwed(): void
    {
        self::scenario()
            ->given(
                self::prepaid('20.00'),
                new BalanceDebited(self::gbp('16.00')),
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('4.00'), self::gbp('16.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::topUp(),
                'gw-dispute-1',
            ))
            ->then(
                new BalanceChargebackRecoveryRestored(
                    self::topUp(),
                    'gw-dispute-1',
                    self::gbp('4.00'),
                    self::gbp('16.00'),
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('4.00'));
                self::assertOwed($balance, self::gbp('0.00'));
            });
    }

    #[Test]
    public function restoringARecoveryOfNothingOnlyClearsWhatWasOwed(): void
    {
        self::scenario()
            ->given(
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('0.00'), self::gbp('20.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::topUp(),
                'gw-dispute-1',
            ))
            ->then(
                new BalanceChargebackRecoveryRestored(
                    self::topUp(),
                    'gw-dispute-1',
                    self::gbp('0.00'),
                    self::gbp('20.00'),
                ),
            )
            ->andState(static function (CustomerBalance $balance): void {
                self::assertInternal($balance, self::gbp('0.00'));
                self::assertOwed($balance, self::gbp('0.00'));
            });
    }

    #[Test]
    public function aRedeliveredRestorationRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::prepaid('20.00'),
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('20.00'), self::gbp('0.00')),
                new BalanceChargebackRecoveryRestored(
                    self::topUp(),
                    'gw-dispute-1',
                    self::gbp('20.00'),
                    self::gbp('0.00'),
                ),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::topUp(),
                'gw-dispute-1',
            ))
            ->thenNothingHappened()
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('20.00')));
    }

    #[Test]
    public function restoringARecoveryTheBalanceNeverRecordedIsRefused(): void
    {
        self::scenario()
            ->given(
                self::prepaid('20.00'),
                new BalanceChargebackRecovered(self::topUp(), 'gw-dispute-1', self::gbp('20.00'), self::gbp('0.00')),
            )
            ->when(static fn(CustomerBalance $balance) => $balance->restoreChargebackRecovery(
                self::topUp(),
                'gw-dispute-2',
            ))
            ->thenFailsWith(DomainException::class, 'No chargeback recovery is recorded on this balance')
            ->andState(static fn(CustomerBalance $balance) => self::assertInternal($balance, self::gbp('0.00')));
    }
}
