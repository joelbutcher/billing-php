<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Payments\StoredCredentialInitiator;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Event\MandateReferenceAttached;
use JoelButcher\Billing\Core\Payments\Event\MandateRevoked;
use JoelButcher\Billing\Core\Payments\Event\PaymentActionRequired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationIncremented;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentNetworkTransactionRecorded;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class PaymentTest extends TestCase
{
    private const int AT = 1_750_000_000;

    /**
     * A payment is only ever brought into being by `initiate()`, which records
     * `PaymentInitiated`, so every scenario replays that fact rather than starting
     * from an empty stream.
     *
     * {@see self::aFreshAttemptRecordsTheInitiatingFactAlone()} pins `self::initiated()`
     * against what the command actually records, so a drift between the two fails one
     * test instead of silently weakening every `given()` in this file.
     *
     * @return AggregateScenario<Payment>
     */
    private static function scenario(string $id = 'pay-1'): AggregateScenario
    {
        return AggregateScenario::for(Payment::class, PaymentId::fromString($id));
    }

    // --- Fixtures -----------------------------------------------------------

    private static function provider(string $name = 'stripe'): Provider
    {
        return Provider::fromString($name);
    }

    private static function ref(string $type = 'charge', string $id = 'ch_1', string $provider = 'stripe'): ExternalRef
    {
        return new ExternalRef(self::provider($provider), $type, $id);
    }

    /** The direct-debit collection every mandate scenario is submitted and confirmed against. */
    private static function collection(): ExternalRef
    {
        return self::ref('collection', 'co_1', 'gocardless');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function mandate(string $id = 'md-123', string $provider = 'gocardless'): MandateReference
    {
        return new MandateReference(self::ref('mandate', $id, $provider));
    }

    private static function declined(string $provider = 'stripe'): GatewayError
    {
        return new GatewayError(self::provider($provider), 'card_declined', 'Card declined', false, None());
    }

    private static function insufficientFunds(): GatewayError
    {
        return new GatewayError(self::provider('gocardless'), 'insufficient_funds', 'No funds', true, None());
    }

    private static function initiate(
        MethodFamily $family,
        string $amount = '42.00',
        string $id = 'pay-1',
        string $provider = 'stripe',
        ?StoredCredential $storedCredential = null,
    ): Payment {
        return Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString($id),
                $family,
                self::gbp($amount),
                self::provider($provider),
                Some(OrderId::fromString('order-1')),
                None(),
                Option::from($storedCredential),
            ),
        );
    }

    /**
     * @return EventSourcedAggregateRootRepository<Payment>
     */
    private static function repository(): EventSourcedAggregateRootRepository
    {
        return new EventSourcedAggregateRootRepository(Payment::class, new InMemoryMessageRepository());
    }

    // --- Prior facts, for replay --------------------------------------------

    private static function initiated(
        MethodFamily $family,
        string $amount = '42.00',
        string $provider = 'stripe',
    ): PaymentInitiated {
        return new PaymentInitiated(
            $family,
            self::gbp($amount),
            self::provider($provider),
            Some(OrderId::fromString('order-1')),
            None(),
        );
    }

    /**
     * Defaults to a hold that survives a partial capture, because most scenarios here exercise
     * accumulating slices. The single-capture programme — the commoner one in reality — is
     * always stated explicitly, so a reader can never mistake which is under test.
     */
    private static function authorized(string $amount = '100.00', ?AuthorizationTerms $terms = null): PaymentAuthorized
    {
        return new PaymentAuthorized(
            self::gbp($amount),
            $terms ?? AuthorizationTerms::survivingPartialCapture(self::gbp($amount)),
            self::ref('authorization', 'auth_1'),
        );
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function captured(
        string $amount = '42.00',
        string $chargeId = 'ch_1',
        string $gatewayEventId = 'evt-1',
        int $occurredAt = self::AT,
    ): PaymentCaptured {
        return new PaymentCaptured(
            self::gbp($amount),
            self::ref('charge', $chargeId),
            $gatewayEventId,
            Instant::of($occurredAt),
        );
    }

    private static function submitted(): PaymentSubmitted
    {
        return new PaymentSubmitted(self::collection());
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function confirmed(
        string $amount = '42.00',
        string $gatewayEventId = 'evt-1',
        int $occurredAt = self::AT,
    ): PaymentConfirmed {
        return new PaymentConfirmed(self::gbp($amount), self::collection(), $gatewayEventId, Instant::of($occurredAt));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function disputed(
        string $amount,
        ExternalRef $reference,
        string $gatewayEventId,
        int $occurredAt,
    ): PaymentDisputed {
        return new PaymentDisputed(self::gbp($amount), $reference, $gatewayEventId, Instant::of($occurredAt));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private static function disputeFee(
        string $amount = '15.00',
        string $gatewayEventId = 'evt-fee',
        string $currency = 'GBP',
    ): PaymentDisputeFeeCharged {
        return new PaymentDisputeFeeCharged(
            Money::of($amount, $currency),
            self::ref('dispute_fee', 'fee_1'),
            $gatewayEventId,
            Instant::of(self::AT + 10),
        );
    }

    // --- Staged acceptance scenarios --------------------------------------

    #[Test]
    public function anInstantChargeCapturesAndYieldsAChargeTransaction(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('42.00'),
                self::ref(),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::captured())
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()))
            // The ledger fact is derived from the event the root actually recorded, which
            // `then()` has just pinned by value. Rebuilding the event to feed the factory
            // would drive it from this test's belief about the recording instead.
            ->andReleased(static function (array $released): void {
                self::assertInstanceOf(PaymentCaptured::class, $released[0]);

                $charge = PaymentTransactionFactory::fromCaptured(
                    $released[0],
                    TransactionId::fromString('txn-1'),
                    PaymentId::fromString('pay-1'),
                );

                self::assertInstanceOf(Charge::class, $charge->type);
                self::assertTrue($charge->money->isEqualTo(self::gbp('42.00')));
                self::assertSame('pay-1', $charge->provenance->reference);
            });
    }

    #[Test]
    public function aThreeDSChallengeParksTheChargeAwaitingThePayer(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->requireAction(self::ref('redirect', '3ds_1')))
            ->then(new PaymentActionRequired(self::ref('redirect', '3ds_1')))
            ->andState(static fn(Payment $payment) => self::assertSame(
                PaymentState::RequiresAction,
                $payment->state(),
            ));
    }

    #[Test]
    public function captureResumesOnceThePayerHasMetTheChallenge(): void
    {
        // The deferred half of the 3DS narrative: one interaction each, so the
        // challenge and the capture that follows it are separate scenarios.
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant), new PaymentActionRequired(self::ref('redirect', '3ds_1')))
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('42.00'),
                self::ref(),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::captured())
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function aDuplicatedConfirmationWebhookChangesNothingTwice(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant), self::captured())
            // The same gateway event id, redelivered.
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('42.00'),
                self::ref(),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenNothingHappened()
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Captured, $payment->state());
                // Nor did the redelivery double-count what the first capture settled.
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('42.00')));
            });
    }

    #[Test]
    public function aDeclineIsAValueCarryingItsErrorCode(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->fail(self::declined(), 'evt-1'))
            ->then(new PaymentFailed(self::declined(), 'evt-1'))
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Failed, $payment->state());
                self::assertTrue(
                    $payment->failure()->isSomeAnd(static fn(GatewayError $e): bool => $e->code === 'card_declined'),
                );
            });
    }

    #[Test]
    public function theRetryAfterADeclineIsADistinctNewAttempt(): void
    {
        // Two roots, and the point is that they are two: a scenario runs one
        // interaction against one stream and cannot express the comparison.
        $first = self::initiate(MethodFamily::Instant, id: 'pay-1');
        $first->fail(self::declined(), 'evt-1');

        $second = self::initiate(MethodFamily::Instant, id: 'pay-2');
        $second->capture(self::gbp('42.00'), self::ref(), 'evt-2', Instant::of(self::AT));

        self::assertFalse($first->aggregateRootId()->equals($second->aggregateRootId()));
        self::assertSame(PaymentState::Failed, $first->state());
        self::assertSame(PaymentState::Captured, $second->state());
    }

    #[Test]
    public function anAuthorizationWhoseHoldSurvivesCapturesPartiallyThenFully(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::survivingPartialCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('40.00'),
                self::ref('charge', 'ch_2'),
                'evt-2',
                Instant::of(self::AT + 1),
            ))
            ->then(self::captured('40.00', 'ch_2', 'evt-2', self::AT + 1))
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Captured, $payment->state());
                // The replayed partial capture accumulated: 60.00 + 40.00 exhausts the authorization.
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('100.00')));
            });
    }

    #[Test]
    public function anAuthorizationCanBeVoided(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::AuthCapture, '100.00'), self::authorized())
            ->when(static fn(Payment $payment) => $payment->void(self::ref('authorization', 'auth_1')))
            ->then(new PaymentVoided(self::ref('authorization', 'auth_1')))
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Voided, $payment->state()));
    }

    #[Test]
    public function anUnexercisedAuthorizationExpires(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::AuthCapture, '100.00'), self::authorized())
            ->when(static fn(Payment $payment) => $payment->expireAuthorization(Instant::of(self::AT + 3600)))
            ->then(new PaymentAuthorizationExpired(Instant::of(self::AT + 3600)))
            ->andState(static fn(Payment $payment) => self::assertSame(
                PaymentState::AuthorizationExpired,
                $payment->state(),
            ));
    }

    #[Test]
    public function aDirectDebitIsSubmittedToTheScheme(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'))
            ->when(static fn(Payment $payment) => $payment->submit(self::collection()))
            ->then(self::submitted())
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Submitted, $payment->state()));
    }

    #[Test]
    public function aDirectDebitConfirmsDaysAfterSubmissionAndYieldsACharge(): void
    {
        // The second half of the collection narrative — submission is its own scenario
        // above, so this one interaction is the confirmation that arrives days later.
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'), self::submitted())
            ->when(static fn(Payment $payment) => $payment->confirm(
                self::gbp('42.00'),
                self::collection(),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::confirmed())
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Confirmed, $payment->state()))
            ->andReleased(static function (array $released): void {
                self::assertInstanceOf(PaymentConfirmed::class, $released[0]);

                $charge = PaymentTransactionFactory::fromConfirmed(
                    $released[0],
                    TransactionId::fromString('txn-1'),
                    PaymentId::fromString('pay-1'),
                );

                self::assertInstanceOf(Charge::class, $charge->type);
            });
    }

    #[Test]
    public function aDirectDebitFailsBeforeConfirmationWithoutProducingATransaction(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'), self::submitted())
            ->when(static fn(Payment $payment) => $payment->fail(self::insufficientFunds(), 'evt-1'))
            // Exhaustive and ordered: the failure is the *only* fact recorded, so no
            // charge-bearing event (PaymentConfirmed, PaymentCaptured) can have slipped out
            // alongside it.
            ->then(new PaymentFailed(self::insufficientFunds(), 'evt-1'))
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Failed, $payment->state()));
    }

    #[Test]
    public function aLateFailureAfterConfirmationMarksThePaymentDisputedAndYieldsAChargeback(): void
    {
        $indemnity = self::ref('indemnity', 'ic_1', 'gocardless');
        $chargebackFact = self::disputed('42.00', $indemnity, 'evt-2', self::AT + 86_400);

        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                self::submitted(),
                self::confirmed(),
            )
            ->when(static fn(Payment $payment) => $payment->dispute(
                self::gbp('42.00'),
                $indemnity,
                'evt-2',
                Instant::of(self::AT + 86_400),
            ))
            ->then($chargebackFact)
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Disputed, $payment->state()))
            ->andReleased(static function (array $released): void {
                self::assertInstanceOf(PaymentDisputed::class, $released[0]);

                $chargeback = PaymentTransactionFactory::fromDisputed(
                    $released[0],
                    TransactionId::fromString('txn-2'),
                    PaymentId::fromString('pay-1'),
                );

                self::assertInstanceOf(Chargeback::class, $chargeback->type);
                self::assertSame('pay-1', $chargeback->provenance->reference);
            });
    }

    #[Test]
    public function aMandateReferenceAttachesAsATokenOnly(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'))
            ->when(static function (Payment $payment): void {
                // Asserted before the interaction, inside the closure: a fresh attempt
                // holds no mandate, so the attachment below is what puts one there.
                self::assertTrue($payment->mandate()->isNone());

                $payment->attachMandateReference(self::mandate());
            })
            ->then(new MandateReferenceAttached(self::mandate()))
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment->mandate()->isSomeAnd(static fn(MandateReference $m): bool => $m->equals(self::mandate())),
            ));
    }

    #[Test]
    public function revokingAMandateReleasesTheToken(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                new MandateReferenceAttached(self::mandate()),
            )
            ->when(static fn(Payment $payment) => $payment->revokeMandate())
            ->then(new MandateRevoked())
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->mandate()->isNone()));
    }

    // --- Invariants -------------------------------------------------------

    #[Test]
    public function aFailedAttemptIsTerminalAndCannotTransitionAgain(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant), new PaymentFailed(self::declined(), 'evt-1'))
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('42.00'),
                self::ref(),
                'evt-2',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot capture a payment in the failed state.')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Failed, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('0.00')));
            });
    }

    #[Test]
    public function aPartialCaptureCannotExceedTheAuthorizedAmount(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized(),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            // 60.00 of the 100.00 authorization is already captured; 50.00 more overruns it.
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('50.00'),
                self::ref('charge', 'ch_2'),
                'evt-2',
                Instant::of(self::AT + 1),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            )
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Captured, $payment->state());
                // The refusal settled nothing: the first capture's total stands.
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('60.00')));
            });
    }

    #[Test]
    public function anInstantCaptureCannotExceedTheFaceAmount(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant, '42.00'))
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('50.00'),
                self::ref(),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            )
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Initiated, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('0.00')));
            });
    }

    #[Test]
    public function aDisputeIsOnlyReachableFromASettledState(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->dispute(
                self::gbp('42.00'),
                self::ref('indemnity', 'ic_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot dispute a payment in the initiated state.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Initiated, $payment->state()));
    }

    #[Test]
    public function aDisputedPaymentCannotCaptureAgainBypassingResolution(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized(),
                self::captured('60.00', 'ch_1', 'evt-1'),
                self::disputed('60.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('40.00'),
                self::ref('charge', 'ch_2'),
                'evt-3',
                Instant::of(self::AT + 2),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot capture a payment in the disputed state.')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Disputed, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('60.00')));
            });
    }

    #[Test]
    public function aDisputedDirectDebitCannotConfirmAgainBypassingResolution(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                self::submitted(),
                self::confirmed(),
                self::disputed('42.00', self::ref('indemnity', 'ic_1', 'gocardless'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->confirm(
                self::gbp('42.00'),
                self::collection(),
                'evt-3',
                Instant::of(self::AT + 2),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot confirm a payment in the disputed state.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Disputed, $payment->state()));
    }

    #[Test]
    public function aGatewayReferenceFromAnotherProviderIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant, provider: 'stripe'))
            // A webhook carrying an Adyen reference must never land on a Stripe-initiated stream.
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('42.00'),
                self::ref('charge', 'ch_1', 'adyen'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(DomainException::class, 'a payment stream cannot mix providers')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Initiated, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('0.00')));
            });
    }

    #[Test]
    public function aGatewayErrorFromAnotherProviderIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant, provider: 'stripe'))
            ->when(static fn(Payment $payment) => $payment->fail(self::declined('adyen'), 'evt-1'))
            ->thenFailsWith(DomainException::class, 'a payment stream cannot mix providers')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Initiated, $payment->state());
                // No foreign decline was absorbed onto the attempt.
                self::assertTrue($payment->failure()->isNone());
            });
    }

    #[Test]
    public function aMandateFromAnotherProviderIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'))
            ->when(static fn(Payment $payment) => $payment->attachMandateReference(self::mandate('md-1', 'stripe')))
            ->thenFailsWith(DomainException::class, 'a payment stream cannot mix providers')
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->mandate()->isNone()));
    }

    #[Test]
    public function aDisputeCannotExceedTheCapturedTotal(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant, '42.00'), self::captured())
            // Only 42.00 settled, so a 50.00 chargeback is impossible.
            ->when(static fn(Payment $payment) => $payment->dispute(
                self::gbp('50.00'),
                self::ref('dispute', 'dp_1'),
                'evt-2',
                Instant::of(self::AT + 1),
            ))
            ->thenFailsWith(DomainException::class, 'A dispute cannot exceed the captured or confirmed amount.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function anEscalatedDisputeMayReclaimWhatAWonStageReturned(): void
    {
        // A card dispute is multi-stage: the issuer can escalate a claim the merchant won at
        // second presentment to pre-arbitration and take the money again. Winning returned the
        // full settled amount, so the full settled amount is genuinely at risk again — a bound
        // that treated the won claim as still consumed would refuse the escalation, and a
        // webhook consumer would then throw on an event it could never handle.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized(),
                self::captured('100.00', 'ch_1', 'evt-1'),
                self::disputed('100.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Won, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->dispute(
                self::gbp('100.00'),
                self::ref('dispute', 'dp_2'),
                'evt-4',
                Instant::of(self::AT + 2),
            ))
            ->then(self::disputed('100.00', self::ref('dispute', 'dp_2'), 'evt-4', self::AT + 2))
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Disputed, $payment->state()));
    }

    #[Test]
    public function aSecondClaimWhileOneIsOpenIsRefused(): void
    {
        // The invariant the settled-amount bound relies on: at most one claim is ever open, so
        // the bound has only one claim to weigh and never needs to accumulate across them.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant, '100.00'),
                self::captured('100.00', 'ch_1', 'evt-1'),
                self::disputed('40.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->dispute(
                self::gbp('40.00'),
                self::ref('dispute', 'dp_2'),
                'evt-3',
                Instant::of(self::AT + 2),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot dispute a payment in the disputed state.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Disputed, $payment->state()));
    }

    #[Test]
    public function initiatingWithAPaymentMethodFromAnotherProviderIsRejected(): void
    {
        self::scenario()
            ->whenCreating(static fn(): Payment => Payment::initiate(
                new InitiatePayment(
                    PaymentId::fromString('pay-1'),
                    MethodFamily::Instant,
                    self::gbp('42.00'),
                    self::provider('stripe'),
                    None(),
                    Some(new PaymentMethodToken(self::ref('payment_method', 'pm-1', 'adyen'))),
                ),
            ))
            ->thenFailsWith(DomainException::class);
    }

    #[Test]
    public function theFamilyGuardRejectsAnIllegalTransitionSuchAsVoidingAnInstantCharge(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->void(self::ref('authorization', 'auth_1')))
            ->thenFailsWith(DomainException::class, 'Cannot void a payment in the initiated state.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Initiated, $payment->state()));
    }

    #[Test]
    public function aCaptureInADifferentCurrencyIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::AuthCapture, '100.00'), self::authorized())
            ->when(static fn(Payment $payment) => $payment->capture(
                Money::of('60.00', 'USD'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(DomainException::class, 'The amount currency must match the payment currency GBP.')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Authorized, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('0.00')));
            });
    }

    #[Test]
    public function revokingWithNoMandateHeldIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate))
            ->when(static fn(Payment $payment) => $payment->revokeMandate())
            ->thenFailsWith(DomainException::class, 'No mandate reference is held, so none can be revoked.')
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->mandate()->isNone()));
    }

    #[Test]
    public function attachingASecondMandateWhileOneIsHeldIsRejected(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                new MandateReferenceAttached(self::mandate('md-1')),
            )
            ->when(static fn(Payment $payment) => $payment->attachMandateReference(self::mandate('md-2')))
            ->thenFailsWith(
                DomainException::class,
                'A mandate reference is already held; revoke it before attaching another.',
            )
            // The held mandate is the first one — a refusal never swaps the token.
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment
                    ->mandate()
                    ->isSomeAnd(static fn(MandateReference $m): bool => $m->equals(self::mandate('md-1'))),
            ));
    }

    #[Test]
    public function aResolvedDisputeRestoresThePreDisputeSettledState(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->resolveDispute(DisputeOutcome::Won, 'evt-3'))
            ->then(new PaymentDisputeResolved(DisputeOutcome::Won, 'evt-3'))
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function idempotencySurvivesReconstitutionFromTheStream(): void
    {
        // A repository round-trip: the point is that the processed-event set rebuilds
        // from persisted history, which a scenario's in-memory replay cannot demonstrate.
        $repository = self::repository();
        $payment = self::initiate(MethodFamily::Instant);
        $payment->capture(self::gbp('42.00'), self::ref(), 'evt-1', Instant::of(self::AT));
        $repository->persist($payment);

        $reconstituted = $repository->retrieve(PaymentId::fromString('pay-1'));
        self::assertInstanceOf(Payment::class, $reconstituted);

        // A webhook redelivered after persistence must still be a no-op.
        $reconstituted->capture(self::gbp('42.00'), self::ref(), 'evt-1', Instant::of(self::AT));

        self::assertCount(0, $reconstituted->releaseEvents());
        self::assertSame(PaymentState::Captured, $reconstituted->state());
    }

    #[Test]
    public function aFreshAttemptRecordsTheInitiatingFactAlone(): void
    {
        // This also anchors `self::initiated()`: every scenario in this file replays
        // that helper as its opening fact, so a divergence from what the command
        // actually records must fail here rather than silently weakening every given().
        self::scenario()
            ->whenCreating(static fn(): Payment => self::initiate(MethodFamily::Instant))
            ->then(self::initiated(MethodFamily::Instant))
            ->andState(static function (Payment $payment): void {
                self::assertTrue($payment->capturedTotal()->isEqualTo(Money::zero('GBP')));
                self::assertTrue($payment->amount()->isEqualTo(self::gbp('42.00')));
                self::assertSame(MethodFamily::Instant, $payment->family());
                self::assertTrue(
                    $payment
                        ->orderId()
                        ->isSomeAnd(static fn(OrderId $id): bool => $id->equals(OrderId::fromString('order-1'))),
                );
            });
    }

    #[Test]
    public function aWonDisputeOnADirectDebitRestoresTheConfirmedState(): void
    {
        // The card path restores `Captured`; this pins that the origin is really read back
        // rather than assumed, because a direct debit settles into `Confirmed` instead.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                self::submitted(),
                self::confirmed(),
                self::disputed('42.00', self::ref('indemnity', 'ic_1', 'gocardless'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->resolveDispute(DisputeOutcome::Won, 'evt-3'))
            ->then(new PaymentDisputeResolved(DisputeOutcome::Won, 'evt-3'))
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Confirmed, $payment->state()));
    }

    #[Test]
    public function aLostDisputeEndsTheAttemptWithTheMoneyStillReversed(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->resolveDispute(DisputeOutcome::Lost, 'evt-3'))
            ->then(new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'))
            ->andState(static function (Payment $payment): void {
                // Terminal, and distinguishable from a dispute still being fought — which is the
                // whole point: before this state existed, a loss looked exactly like an open case.
                self::assertSame(PaymentState::DisputeLost, $payment->state());
                // The capture is still a fact. A chargeback reverses money in the ledger; it does
                // not un-happen the capture, so the settled total is untouched.
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('42.00')));
            });
    }

    #[Test]
    public function aLostDisputeCannotBeResolvedASecondTime(): void
    {
        // An amended scheme decision arriving under a new event id must be refused rather
        // than moving a terminal attempt back into a settled state.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->resolveDispute(DisputeOutcome::Won, 'evt-4'))
            ->thenFailsWith(DomainException::class, 'Only a disputed payment can have its dispute resolved.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::DisputeLost, $payment->state()));
    }

    #[Test]
    public function aLostDisputeCannotBeCapturedAgain(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized(),
                self::captured('60.00', 'ch_1', 'evt-1'),
                self::disputed('60.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('40.00'),
                self::ref('charge', 'ch_2'),
                'evt-4',
                Instant::of(self::AT + 2),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot capture a payment in the dispute_lost state.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::DisputeLost, $payment->state()));
    }

    #[Test]
    public function aLostDisputeRefusesANetworkTransactionReference(): void
    {
        // Terminal means no fact chains to it either: a lost dispute reverses the one
        // transaction that might otherwise have anchored a future merchant-initiated charge.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->recordNetworkTransaction(self::ref(
                'network_transaction',
                'ntid_1',
            )))
            ->thenFailsWith(
                DomainException::class,
                'Cannot record a network transaction reference against a payment in the dispute_lost state.',
            )
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->networkTransaction()->isNone()));
    }

    #[Test]
    public function aLostDisputeRefusesAMandateReferenceAttachment(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Mandate, provider: 'gocardless'),
                self::submitted(),
                self::confirmed(),
                self::disputed('42.00', self::ref('indemnity', 'ic_1', 'gocardless'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->attachMandateReference(self::mandate()))
            ->thenFailsWith(
                DomainException::class,
                'Cannot attach a mandate reference to a payment in the dispute_lost state.',
            )
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->mandate()->isNone()));
    }

    #[Test]
    public function aRedeliveredResolutionChangesNothing(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->resolveDispute(DisputeOutcome::Lost, 'evt-3'))
            ->thenNothingHappened()
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::DisputeLost, $payment->state()));
    }

    #[Test]
    public function aDisputeFeeIsRecordedWithoutMovingTheAttemptsState(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->then(self::disputeFee())
            ->andState(static function (Payment $payment): void {
                // A fee is a cost, not a step: the claim is still open.
                self::assertSame(PaymentState::Disputed, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('42.00')));
            })
            // The ledger fact is derived from the event the root recorded, and it must keep its
            // provenance to the payment — that is the whole reason the fee is modelled here
            // rather than picked up later as an anonymous Fee on a payout report.
            ->andReleased(static function (array $released): void {
                self::assertInstanceOf(PaymentDisputeFeeCharged::class, $released[0]);

                $fee = PaymentTransactionFactory::fromDisputeFeeCharged(
                    $released[0],
                    TransactionId::fromString('txn-1'),
                    PaymentId::fromString('pay-1'),
                );

                self::assertInstanceOf(DisputeFee::class, $fee->type);
                self::assertTrue($fee->money->isEqualTo(self::gbp('15.00')));
                self::assertSame('pay-1', $fee->provenance->reference);
            });
    }

    #[Test]
    public function aDisputeFeeIsStillChargedAfterAWonDispute(): void
    {
        // The scheme charges it either way, and acquirers commonly debit it at resolution
        // rather than at the claim — so a fee arriving against a restored payment is the
        // ordinary case, not an anomaly.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Won, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->then(self::disputeFee())
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function aDisputeFeeIsStillChargedAfterALostDispute(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-3'),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->then(self::disputeFee())
            // Terminal for the attempt, but the cost still lands — and lands without
            // resurrecting it.
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::DisputeLost, $payment->state()));
    }

    #[Test]
    public function twoDisputeFeesForAnEscalatedCaseBothLand(): void
    {
        // Second presentment and arbitration are each charged, so nothing bounds the count.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                self::disputeFee('15.00', 'evt-fee'),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee-2',
                Instant::of(self::AT + 10),
            ))
            ->then(self::disputeFee('15.00', 'evt-fee-2'));
    }

    #[Test]
    public function aDisputeFeeMayBeLeviedInTheSettlementCurrencyRatherThanThePaymentsOwn(): void
    {
        // The scheme charges in the merchant's settlement currency, which need not be the
        // presentment currency of the charge. Refusing that would reject a legitimate fact.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                Money::of('20.00', 'USD'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->then(self::disputeFee('20.00', 'evt-fee', 'USD'));
    }

    #[Test]
    public function aDisputeFeeOnAPaymentThatWasNeverDisputedIsRejected(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant), self::captured())
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->thenFailsWith(DomainException::class, 'A dispute fee can only be charged once a dispute has been raised.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function aDisputeFeeFromAnotherProviderIsRejected(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant, provider: 'stripe'),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1', 'adyen'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->thenFailsWith(DomainException::class, 'a payment stream cannot mix providers')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Disputed, $payment->state()));
    }

    #[Test]
    public function aRedeliveredDisputeFeeChangesNothing(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                self::captured(),
                self::disputed('42.00', self::ref('dispute', 'dp_1'), 'evt-2', self::AT + 1),
                self::disputeFee(),
            )
            ->when(static fn(Payment $payment) => $payment->chargeDisputeFee(
                self::gbp('15.00'),
                self::ref('dispute_fee', 'fee_1'),
                'evt-fee',
                Instant::of(self::AT + 10),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aPartialCaptureThatReleasedTheHoldRefusesASecondDraw(): void
    {
        // The commoner programme: the first capture releases the residual hold, so the
        // remaining 40.00 is not there to be taken.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('40.00'),
                self::ref('charge', 'ch_2'),
                'evt-2',
                Instant::of(self::AT + 1),
            ))
            // Told apart from the ceiling refusal on purpose: 40.00 is well inside the 100.00
            // authorized, so "exceeds the authorized amount" would send an integrator to the
            // wrong number when what they need is an incremental authorization.
            ->thenFailsWith(DomainException::class, 'The unused authorization hold was released by the first capture')
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Captured, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('60.00')));
            });
    }

    #[Test]
    public function aFurtherCaptureCannotBeRequestedAgainstAReleasedHold(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->requestCapture(self::gbp('40.00')))
            ->thenFailsWith(DomainException::class, 'The unused authorization hold was released by the first capture');
    }

    #[Test]
    public function anOvercaptureAllowanceLetsACaptureExceedTheAmountHeld(): void
    {
        // Tips: the hold is for the bill, the capture is for the bill plus the gratuity.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', new AuthorizationTerms(false, self::gbp('15.00'))),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('115.00'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::captured('115.00', 'ch_1', 'evt-1'))
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment->capturedTotal()->isEqualTo(self::gbp('115.00')),
            ));
    }

    #[Test]
    public function aCaptureBeyondTheOvercaptureAllowanceIsRefused(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', new AuthorizationTerms(false, self::gbp('15.00'))),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('115.01'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            )
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Authorized, $payment->state()));
    }

    #[Test]
    public function withNoAllowanceTheHoldItselfIsTheCeiling(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('100.01'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            );
    }

    #[Test]
    public function anOvercaptureAllowanceInAnotherCurrencyIsRejectedAtAuthorization(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::AuthCapture, '100.00'))
            ->when(static fn(Payment $payment) => $payment->authorize(
                self::gbp('100.00'),
                new AuthorizationTerms(false, Money::of('15.00', 'USD')),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(DomainException::class, 'The amount currency must match the payment currency GBP.')
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Initiated, $payment->state()));
    }

    #[Test]
    public function aLiveHoldCanBeIncremented(): void
    {
        // The hotel case: an estimate placed before the total was known, then grown.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
            )
            ->when(static fn(Payment $payment) => $payment->incrementAuthorization(
                self::gbp('50.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->then(new PaymentAuthorizationIncremented(self::gbp('50.00'), self::ref('authorization', 'auth_1')))
            // An increment raises the hold; it does not draw on it, so nothing about the
            // attempt's position changes.
            ->andState(static function (Payment $payment): void {
                self::assertSame(PaymentState::Authorized, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('0.00')));
            });
    }

    #[Test]
    public function twoIncrementsAccumulateIntoTheCeiling(): void
    {
        // Additive, so replaying a run of increments rebuilds the ceiling: 100 + 20 + 30.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                new PaymentAuthorizationIncremented(self::gbp('20.00'), self::ref('authorization', 'auth_1')),
                new PaymentAuthorizationIncremented(self::gbp('30.00'), self::ref('authorization', 'auth_1')),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('150.00'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::captured('150.00', 'ch_1', 'evt-1'))
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment->capturedTotal()->isEqualTo(self::gbp('150.00')),
            ));
    }

    #[Test]
    public function aCaptureBeyondTheIncrementedCeilingIsStillRefused(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                new PaymentAuthorizationIncremented(self::gbp('50.00'), self::ref('authorization', 'auth_1')),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('150.01'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            );
    }

    #[Test]
    public function aHoldAlreadyReleasedByItsFirstCaptureCannotBeIncremented(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->incrementAuthorization(
                self::gbp('50.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'An authorization can only be incremented while its hold is still drawable.',
            )
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment->capturedTotal()->isEqualTo(self::gbp('60.00')),
            ));
    }

    #[Test]
    public function aSurvivingHoldCanStillBeIncrementedAfterAPartialCapture(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::survivingPartialCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->incrementAuthorization(
                self::gbp('50.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->then(new PaymentAuthorizationIncremented(self::gbp('50.00'), self::ref('authorization', 'auth_1')));
    }

    #[Test]
    public function aPartialReversalGivesBackTheResidualAndLeavesTheAttemptWhereItWas(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::survivingPartialCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->reverseAuthorization(
                self::gbp('40.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->then(new PaymentAuthorizationReversed(self::gbp('40.00'), self::ref('authorization', 'auth_1')))
            ->andState(static function (Payment $payment): void {
                // Not a void: the attempt is still exactly where it was, and the 60.00 already
                // captured is untouched.
                self::assertSame(PaymentState::Captured, $payment->state());
                self::assertTrue($payment->capturedTotal()->isEqualTo(self::gbp('60.00')));
            });
    }

    #[Test]
    public function aReleasedResidualIsNoLongerCapturable(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::survivingPartialCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
                new PaymentAuthorizationReversed(self::gbp('40.00'), self::ref('authorization', 'auth_1')),
            )
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('0.01'),
                self::ref('charge', 'ch_2'),
                'evt-2',
                Instant::of(self::AT + 1),
            ))
            ->thenFailsWith(
                DomainException::class,
                'The cumulative captured amount cannot exceed the authorized amount.',
            );
    }

    #[Test]
    public function aReversalCannotReachMoneyAlreadyCaptured(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::survivingPartialCapture(self::gbp('100.00'))),
                self::captured('60.00', 'ch_1', 'evt-1'),
            )
            // A penny past the undrawn 40.00 would be reaching into money that has moved.
            ->when(static fn(Payment $payment) => $payment->reverseAuthorization(
                self::gbp('40.01'),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'An authorization reversal cannot exceed the undrawn part of the hold.',
            )
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Captured, $payment->state()));
    }

    #[Test]
    public function aReversalIsBoundedByTheHoldNotByTheOvercaptureAllowance(): void
    {
        // Terms allow captures to run 15.00 over the authorized amount, so the capture ceiling
        // (115.00) is 15.00 wider than the hold (100.00). The 100.00 already captured has drawn
        // the hold down to nothing, so nothing is left to reverse — even though 15.00 of ceiling
        // headroom remains for a further capture.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', new AuthorizationTerms(true, self::gbp('15.00'))),
                self::captured('100.00', 'ch_1', 'evt-1'),
            )
            ->when(static fn(Payment $payment) => $payment->reverseAuthorization(
                self::gbp('15.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'An authorization reversal cannot exceed the undrawn part of the hold.',
            )
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment->capturedTotal()->isEqualTo(self::gbp('100.00')),
            ));
    }

    #[Test]
    public function aReversalCannotClaimTheOvercaptureAllowanceAsUndrawnHold(): void
    {
        // Nothing captured yet, so the whole 100.00 hold is undrawn — but the 115.00 ceiling
        // includes 15.00 of capture tolerance that was never part of the hold. A reversal for
        // the full ceiling must be refused; only the hold itself is reversible.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', new AuthorizationTerms(true, self::gbp('15.00'))),
            )
            ->when(static fn(Payment $payment) => $payment->reverseAuthorization(
                self::gbp('115.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'An authorization reversal cannot exceed the undrawn part of the hold.',
            );
    }

    #[Test]
    public function aPartialReversalIsNotAVoid(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                new PaymentAuthorizationReversed(self::gbp('40.00'), self::ref('authorization', 'auth_1')),
            )
            // Still authorized, and the 60.00 left on the hold is still capturable — which is the
            // whole distinction from a void.
            ->when(static fn(Payment $payment) => $payment->capture(
                self::gbp('60.00'),
                self::ref('charge', 'ch_1'),
                'evt-1',
                Instant::of(self::AT),
            ))
            ->then(self::captured('60.00', 'ch_1', 'evt-1'));
    }

    #[Test]
    public function aVoidedAuthorizationCannotBePartiallyReversed(): void
    {
        self::scenario()
            ->given(
                self::initiated(MethodFamily::AuthCapture, '100.00'),
                self::authorized('100.00', AuthorizationTerms::singleCapture(self::gbp('100.00'))),
                new PaymentVoided(self::ref('authorization', 'auth_1')),
            )
            ->when(static fn(Payment $payment) => $payment->reverseAuthorization(
                self::gbp('40.00'),
                self::ref('authorization', 'auth_1'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'An authorization can only be reversed while its hold is still drawable.',
            )
            ->andState(static fn(Payment $payment) => self::assertSame(PaymentState::Voided, $payment->state()));
    }

    #[Test]
    public function aRecurringAttemptCarriesItsStoredCredential(): void
    {
        $credential = StoredCredential::merchantInitiated(self::ref('network_transaction', 'ntid_1'));

        self::scenario()
            ->whenCreating(static fn(): Payment => self::initiate(
                MethodFamily::Recurring,
                storedCredential: $credential,
            ))
            ->andState(static function (Payment $payment) use ($credential): void {
                // The family finally means something: it is a stored-credential series, and the
                // scheme context the series needs travels with the attempt.
                self::assertSame(MethodFamily::Recurring, $payment->family());
                self::assertSame(
                    StoredCredentialInitiator::Merchant,
                    $payment->storedCredential()->expect('a recurring attempt holds its credential')->initiator,
                );
                self::assertTrue(
                    $payment
                        ->storedCredential()
                        ->expect('a recurring attempt holds its credential')
                        ->initialNetworkTransaction->isSomeAnd(static fn(
                            ExternalRef $ref,
                        ): bool => $ref->equals($credential->initialNetworkTransaction->expect(
                            'constructed with one',
                        ))),
                );
            });
    }

    #[Test]
    public function aRecurringAttemptWithoutAStoredCredentialIsRefused(): void
    {
        self::scenario()
            ->whenCreating(static fn(): Payment => self::initiate(MethodFamily::Recurring))
            ->thenFailsWith(DomainException::class, 'A recurring attempt must carry a stored credential');
    }

    #[Test]
    public function aDirectDebitAttemptCarryingAStoredCredentialIsRefused(): void
    {
        // A direct debit has a scheme mandate, not a card-on-file credential. Tolerating the value
        // here would put inert data on a permanent event shape.
        self::scenario()
            ->whenCreating(static fn(): Payment => self::initiate(
                MethodFamily::Mandate,
                provider: 'gocardless',
                storedCredential: StoredCredential::merchantInitiated(self::ref(
                    'network_transaction',
                    'ntid_1',
                    'gocardless',
                )),
            ))
            ->thenFailsWith(DomainException::class, 'Only a card attempt carries a stored credential');
    }

    #[Test]
    public function anInstantAttemptMayCarryACardOnFileCredential(): void
    {
        // Card-on-file checkout is a one-off charge against a credential stored earlier, so the
        // context is legitimate outside the recurring family.
        self::scenario()
            ->whenCreating(static fn(): Payment => self::initiate(
                MethodFamily::Instant,
                storedCredential: StoredCredential::customerInitiated(self::ref('network_transaction', 'ntid_1')),
            ))
            ->andState(static fn(Payment $payment) => self::assertSame(
                StoredCredentialInitiator::Customer,
                $payment->storedCredential()->expect('the attempt holds its credential')->initiator,
            ));
    }

    #[Test]
    public function theInitialTransactionRecordsTheNetworkReferenceItWasIssued(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Instant))
            ->when(static fn(Payment $payment) => $payment->recordNetworkTransaction(self::ref(
                'network_transaction',
                'ntid_1',
            )))
            ->then(new PaymentNetworkTransactionRecorded(self::ref('network_transaction', 'ntid_1')))
            ->andState(static function (Payment $payment): void {
                self::assertTrue(
                    $payment
                        ->networkTransaction()
                        ->isSomeAnd(static fn(ExternalRef $ref): bool => $ref->equals(self::ref(
                            'network_transaction',
                            'ntid_1',
                        ))),
                );
                // A credential the attempt was issued, not a step it took.
                self::assertSame(PaymentState::Initiated, $payment->state());
            });
    }

    #[Test]
    public function aSecondNetworkReferenceIsRefused(): void
    {
        // Replacing it would silently re-point every future merchant-initiated charge's chain at a
        // different transaction.
        self::scenario()
            ->given(
                self::initiated(MethodFamily::Instant),
                new PaymentNetworkTransactionRecorded(self::ref('network_transaction', 'ntid_1')),
            )
            ->when(static fn(Payment $payment) => $payment->recordNetworkTransaction(self::ref(
                'network_transaction',
                'ntid_2',
            )))
            ->thenFailsWith(DomainException::class, 'A network transaction reference is already held')
            ->andState(static fn(Payment $payment) => self::assertTrue(
                $payment
                    ->networkTransaction()
                    ->isSomeAnd(static fn(ExternalRef $ref): bool => $ref->equals(self::ref(
                        'network_transaction',
                        'ntid_1',
                    ))),
            ));
    }

    #[Test]
    public function aDirectDebitIsIssuedNoNetworkTransactionReference(): void
    {
        self::scenario()
            ->given(self::initiated(MethodFamily::Mandate, provider: 'gocardless'))
            ->when(static fn(Payment $payment) => $payment->recordNetworkTransaction(self::ref(
                'network_transaction',
                'ntid_1',
                'gocardless',
            )))
            ->thenFailsWith(DomainException::class, 'Only a card attempt is issued a network transaction reference')
            ->andState(static fn(Payment $payment) => self::assertTrue($payment->networkTransaction()->isNone()));
    }
}
