<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Payments\StoredCredentialInitiator;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Event\MandateReferenceAttached;
use JoelButcher\Billing\Core\Payments\Event\MandateRevoked;
use JoelButcher\Billing\Core\Payments\Event\PaymentActionRequired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationIncremented;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptureRequested;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentNetworkTransactionRecorded;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(PaymentInitiated::class)]
#[CoversClass(PaymentNetworkTransactionRecorded::class)]
#[CoversClass(PaymentActionRequired::class)]
#[CoversClass(PaymentAuthorizationIncremented::class)]
#[CoversClass(PaymentAuthorizationReversed::class)]
#[CoversClass(PaymentAuthorized::class)]
#[CoversClass(PaymentCaptureRequested::class)]
#[CoversClass(PaymentCaptured::class)]
#[CoversClass(PaymentSubmitted::class)]
#[CoversClass(PaymentConfirmed::class)]
#[CoversClass(PaymentFailed::class)]
#[CoversClass(PaymentVoided::class)]
#[CoversClass(PaymentAuthorizationExpired::class)]
#[CoversClass(PaymentDisputed::class)]
#[CoversClass(PaymentDisputeFeeCharged::class)]
#[CoversClass(PaymentDisputeResolved::class)]
#[CoversClass(MandateReferenceAttached::class)]
#[CoversClass(MandateRevoked::class)]
#[CoversClass(PaymentsEventNames::class)]
#[CoversClass(PaymentsPayloads::class)]
final class PaymentsEventsTest extends TestCase
{
    private const int AT = 1_750_000_000;

    private function ref(string $type = 'charge', string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    #[Test]
    public function paymentInitiatedRoundTripsWithItsOrderAndInstrument(): void
    {
        $event = new PaymentInitiated(
            MethodFamily::Instant,
            Money::of('42.00', 'GBP'),
            Provider::fromString('stripe'),
            Some(OrderId::fromString('order-1')),
            Some(new PaymentMethodToken($this->ref('payment_method', 'pm-1'))),
        );

        $rebuilt = PaymentInitiated::fromPayload($event->toPayload());

        self::assertSame(MethodFamily::Instant, $rebuilt->family);
        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->provider->equals(Provider::fromString('stripe')));
        self::assertTrue($rebuilt->orderId->isSomeAnd(static fn(OrderId $id): bool => $id->equals(OrderId::fromString(
            'order-1',
        ))));
        self::assertTrue($rebuilt->paymentMethod->isSomeAnd(fn(PaymentMethodToken $t): bool => $t->ref->equals($this->ref(
            'payment_method',
            'pm-1',
        ))));
    }

    #[Test]
    public function paymentInitiatedRoundTripsAsAStandaloneAttemptWithoutOrderOrInstrument(): void
    {
        $event = new PaymentInitiated(
            MethodFamily::Mandate,
            Money::of('9.99', 'GBP'),
            Provider::fromString('gocardless'),
            None(),
            None(),
        );

        $rebuilt = PaymentInitiated::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->orderId->isNone());
        self::assertTrue($rebuilt->paymentMethod->isNone());
        self::assertTrue($rebuilt->storedCredential->isNone());
        self::assertSame(MethodFamily::Mandate, $rebuilt->family);
    }

    #[Test]
    public function paymentInitiatedRoundTripsAMerchantInitiatedStoredCredential(): void
    {
        $event = new PaymentInitiated(
            MethodFamily::Recurring,
            Money::of('12.00', 'GBP'),
            Provider::fromString('stripe'),
            None(),
            None(),
            Some(StoredCredential::merchantInitiated($this->ref('network_transaction', 'ntid_1'))),
        );

        $credential = PaymentInitiated::fromPayload($event->toPayload())->storedCredential->expect(
            'a recurring attempt carries its credential',
        );

        // Both halves have to survive: the initiator decides which scheme rules apply, and the
        // reference is what every later charge in the series chains to.
        self::assertSame(StoredCredentialInitiator::Merchant, $credential->initiator);
        self::assertTrue($credential->initialNetworkTransaction->isSomeAnd(fn(ExternalRef $ref): bool => $ref->equals($this->ref(
            'network_transaction',
            'ntid_1',
        ))));
    }

    #[Test]
    public function paymentInitiatedRoundTripsAnInitialCredentialThatReferencesNothingYet(): void
    {
        $event = new PaymentInitiated(
            MethodFamily::Recurring,
            Money::of('12.00', 'GBP'),
            Provider::fromString('stripe'),
            None(),
            None(),
            Some(StoredCredential::initial()),
        );

        $credential = PaymentInitiated::fromPayload($event->toPayload())->storedCredential->expect(
            'a recurring attempt carries its credential',
        );

        self::assertSame(StoredCredentialInitiator::Customer, $credential->initiator);
        self::assertTrue($credential->initialNetworkTransaction->isNone());
    }

    #[Test]
    public function aNetworkTransactionReferenceRoundTrips(): void
    {
        $event = new PaymentNetworkTransactionRecorded($this->ref('network_transaction', 'ntid_1'));

        self::assertTrue(PaymentNetworkTransactionRecorded::fromPayload(
            $event->toPayload(),
        )->networkTransaction->equals($this->ref('network_transaction', 'ntid_1')));
    }

    #[Test]
    public function actionRequiredRoundTripsItsGatewayReference(): void
    {
        $rebuilt = PaymentActionRequired::fromPayload(
            new PaymentActionRequired($this->ref('redirect', '3ds_1'))->toPayload(),
        );

        self::assertTrue($rebuilt->reference->equals($this->ref('redirect', '3ds_1')));
    }

    #[Test]
    public function authorizedRoundTripsAmountAuthorizationRefAndTerms(): void
    {
        $rebuilt = PaymentAuthorized::fromPayload(
            new PaymentAuthorized(
                Money::of('100.00', 'GBP'),
                new AuthorizationTerms(true, Money::of('15.00', 'GBP')),
                $this->ref('authorization', 'auth_1'),
            )->toPayload(),
        );

        self::assertTrue($rebuilt->authorizedAmount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($rebuilt->authorization->equals($this->ref('authorization', 'auth_1')));
        self::assertTrue($rebuilt->terms->holdSurvivesPartialCapture);
        self::assertTrue($rebuilt->terms->overcaptureAllowance->isEqualTo(Money::of('15.00', 'GBP')));
    }

    /**
     * The flag decides whether a second capture is legal at all, so reading a stored `false`
     * back as `true` would resurrect exactly the optimistic model this replaced.
     */
    #[Test]
    public function authorizedRoundTripsASingleCaptureHoldAsSingleCapture(): void
    {
        $event = new PaymentAuthorized(
            Money::of('100.00', 'GBP'),
            AuthorizationTerms::singleCapture(Money::of('100.00', 'GBP')),
            $this->ref('authorization', 'auth_1'),
        );

        self::assertFalse(PaymentAuthorized::fromPayload($event->toPayload())->terms->holdSurvivesPartialCapture);
    }

    #[Test]
    public function captureRequestedRoundTripsItsAmount(): void
    {
        $rebuilt = PaymentCaptureRequested::fromPayload(
            new PaymentCaptureRequested(Money::of('60.00', 'GBP'))->toPayload(),
        );

        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('60.00', 'GBP')));
    }

    #[Test]
    public function capturedRoundTripsAllOfItsFields(): void
    {
        $event = new PaymentCaptured(Money::of('42.00', 'GBP'), $this->ref(), 'evt-1', Instant::of(self::AT));

        $rebuilt = PaymentCaptured::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->reference->equals($this->ref()));
        self::assertSame('evt-1', $rebuilt->gatewayEventId);
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(self::AT)));
    }

    #[Test]
    public function submittedRoundTripsItsCollectionRef(): void
    {
        $rebuilt = PaymentSubmitted::fromPayload(new PaymentSubmitted($this->ref('collection', 'co_1'))->toPayload());

        self::assertTrue($rebuilt->reference->equals($this->ref('collection', 'co_1')));
    }

    #[Test]
    public function confirmedRoundTripsAllOfItsFields(): void
    {
        $event = new PaymentConfirmed(
            Money::of('42.00', 'GBP'),
            $this->ref('collection', 'co_1'),
            'evt-9',
            Instant::of(self::AT),
        );

        $rebuilt = PaymentConfirmed::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->reference->equals($this->ref('collection', 'co_1')));
        self::assertSame('evt-9', $rebuilt->gatewayEventId);
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(self::AT)));
    }

    #[Test]
    public function failedRoundTripsAGatewayErrorCarryingItsProviderCode(): void
    {
        $event = new PaymentFailed(
            new GatewayError(
                Provider::fromString('stripe'),
                'card_declined',
                'Card declined',
                false,
                Some(Type\non_empty_string()->coerce('do_not_honor')),
            ),
            'evt-2',
        );

        $rebuilt = PaymentFailed::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->error->provider->equals(Provider::fromString('stripe')));
        self::assertSame('card_declined', $rebuilt->error->code);
        self::assertSame('Card declined', $rebuilt->error->message);
        self::assertFalse($rebuilt->error->retryable);
        self::assertTrue($rebuilt->error->providerCode->isSomeAnd(static fn(string $c): bool => $c === 'do_not_honor'));
        self::assertSame('evt-2', $rebuilt->gatewayEventId);
    }

    #[Test]
    public function failedRoundTripsAGatewayErrorWithoutAProviderCode(): void
    {
        $event = new PaymentFailed(
            new GatewayError(Provider::fromString('gocardless'), 'insufficient_funds', 'No funds', true, None()),
            'evt-3',
        );

        $rebuilt = PaymentFailed::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->error->providerCode->isNone());
        self::assertTrue($rebuilt->error->retryable);
        self::assertSame('insufficient_funds', $rebuilt->error->code);
    }

    #[Test]
    public function voidedRoundTripsItsAuthorizationRef(): void
    {
        $rebuilt = PaymentVoided::fromPayload(new PaymentVoided($this->ref('authorization', 'auth_1'))->toPayload());

        self::assertTrue($rebuilt->authorization->equals($this->ref('authorization', 'auth_1')));
    }

    #[Test]
    public function authorizationExpiredRoundTripsItsInstant(): void
    {
        $rebuilt = PaymentAuthorizationExpired::fromPayload(
            new PaymentAuthorizationExpired(Instant::of(self::AT))->toPayload(),
        );

        self::assertTrue($rebuilt->expiredAt->isEqualTo(Instant::of(self::AT)));
    }

    #[Test]
    public function anIncrementRoundTripsWhatItAddedAndTheHoldItRaised(): void
    {
        $event = new PaymentAuthorizationIncremented(Money::of('50.00', 'GBP'), $this->ref('authorization', 'auth_1'));

        $rebuilt = PaymentAuthorizationIncremented::fromPayload($event->toPayload());

        // Additive, never absolute: an increment records what it added, so a stream of them
        // rebuilds the ceiling without any one event having to agree with the running total.
        self::assertTrue($rebuilt->additionalAmount->isEqualTo(Money::of('50.00', 'GBP')));
        self::assertTrue($rebuilt->authorization->equals($this->ref('authorization', 'auth_1')));
    }

    #[Test]
    public function aPartialReversalRoundTripsWhatItGaveBack(): void
    {
        $event = new PaymentAuthorizationReversed(Money::of('40.00', 'GBP'), $this->ref('authorization', 'auth_1'));

        $rebuilt = PaymentAuthorizationReversed::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertTrue($rebuilt->authorization->equals($this->ref('authorization', 'auth_1')));
    }

    #[Test]
    public function disputedRoundTripsAllOfItsFields(): void
    {
        $event = new PaymentDisputed(
            Money::of('42.00', 'GBP'),
            $this->ref('indemnity', 'ic_1'),
            'evt-4',
            Instant::of(self::AT),
        );

        $rebuilt = PaymentDisputed::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->reference->equals($this->ref('indemnity', 'ic_1')));
        self::assertSame('evt-4', $rebuilt->gatewayEventId);
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(self::AT)));
    }

    #[Test]
    public function disputeResolvedRoundTripsItsOutcomeAndGatewayEventId(): void
    {
        $won = new PaymentDisputeResolved(DisputeOutcome::Won, 'evt-5');
        $rebuilt = PaymentDisputeResolved::fromPayload($won->toPayload());

        self::assertSame(DisputeOutcome::Won, $rebuilt->outcome);
        self::assertSame('evt-5', $rebuilt->gatewayEventId);
    }

    /**
     * The outcome is what makes a loss expressible at all, so it has to survive the
     * wire in its own right — a payload that dropped it would silently read every
     * stored loss back as a win and put money back that never came back.
     */
    #[Test]
    public function disputeResolvedRoundTripsALossAsALoss(): void
    {
        $lost = new PaymentDisputeResolved(DisputeOutcome::Lost, 'evt-6');

        self::assertSame('lost', $lost->toPayload()['outcome'] ?? null);
        self::assertSame(DisputeOutcome::Lost, PaymentDisputeResolved::fromPayload($lost->toPayload())->outcome);
    }

    #[Test]
    public function aDisputeFeeRoundTripsAllOfItsFields(): void
    {
        $event = new PaymentDisputeFeeCharged(
            Money::of('15.00', 'GBP'),
            $this->ref('dispute_fee', 'fee_1'),
            'evt-6',
            Instant::of(self::AT),
        );

        $rebuilt = PaymentDisputeFeeCharged::fromPayload($event->toPayload());

        self::assertTrue($rebuilt->fee->isEqualTo(Money::of('15.00', 'GBP')));
        self::assertTrue($rebuilt->reference->equals($this->ref('dispute_fee', 'fee_1')));
        self::assertSame('evt-6', $rebuilt->gatewayEventId);
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(self::AT)));
    }

    #[Test]
    public function mandateReferenceAttachedRoundTripsItsToken(): void
    {
        $mandate = new MandateReference($this->ref('mandate', 'md-123'));
        $rebuilt = MandateReferenceAttached::fromPayload(new MandateReferenceAttached($mandate)->toPayload());

        self::assertTrue($rebuilt->mandate->equals($mandate));
    }

    #[Test]
    public function mandateRevokedIsAnEmptyMarkerThatRoundTrips(): void
    {
        self::assertSame([], new MandateRevoked()->toPayload());
        self::assertInstanceOf(MandateRevoked::class, MandateRevoked::fromPayload([]));
    }

    #[Test]
    public function theEventNameMapPinsEveryStableSerializedName(): void
    {
        self::assertSame(
            [
                PaymentInitiated::class => 'billing.payment.initiated',
                PaymentNetworkTransactionRecorded::class => 'billing.payment.network_transaction_recorded',
                PaymentActionRequired::class => 'billing.payment.action_required',
                PaymentAuthorized::class => 'billing.payment.authorized',
                PaymentAuthorizationIncremented::class => 'billing.payment.authorization_incremented',
                PaymentAuthorizationReversed::class => 'billing.payment.authorization_reversed',
                PaymentCaptureRequested::class => 'billing.payment.capture_requested',
                PaymentCaptured::class => 'billing.payment.captured',
                PaymentSubmitted::class => 'billing.payment.submitted',
                PaymentConfirmed::class => 'billing.payment.confirmed',
                PaymentFailed::class => 'billing.payment.failed',
                PaymentVoided::class => 'billing.payment.voided',
                PaymentAuthorizationExpired::class => 'billing.payment.authorization_expired',
                PaymentDisputed::class => 'billing.payment.disputed',
                PaymentDisputeResolved::class => 'billing.payment.dispute_resolved',
                PaymentDisputeFeeCharged::class => 'billing.payment.dispute_fee_charged',
                MandateReferenceAttached::class => 'billing.payment.mandate_reference_attached',
                MandateRevoked::class => 'billing.payment.mandate_revoked',
            ],
            PaymentsEventNames::MAP,
        );
    }
}
