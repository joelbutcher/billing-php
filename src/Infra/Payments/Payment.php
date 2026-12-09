<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentAggregateRoot;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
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
use JoelButcher\Billing\Core\Payments\PaymentLifecycle;
use JoelButcher\Billing\Core\Payments\PaymentPolicy;
use JoelButcher\Billing\Core\Payments\PaymentProviderPolicy;
use LogicException;
use Psl\Iter;
use Superscript\Monads\Option\Option;

/**
 * The EventSauce aggregate root behind {@see PaymentAggregateRoot}: one payment
 * attempt against one provider.
 *
 * Each command method checks {@see PaymentPolicy} before it records, so a refused
 * command leaves the stream untouched. The methods fed by gateway webhooks take
 * the gateway's event id and ignore one they have already processed, because
 * webhook delivery is at-least-once.
 */
final class Payment implements PaymentAggregateRoot
{
    /** @use AggregateRootBehaviour<\JoelButcher\Billing\Contracts\Payments\PaymentId> */
    use AggregateRootBehaviour;

    private PaymentState $state;

    private MethodFamily $family;

    /** The gateway/lender this attempt was initiated against — every gateway-sourced value must match it. */
    private Provider $provider;

    private Money $amount;

    /**
     * The ceiling captures may accumulate to: the face amount, or — once authorized — the
     * authorized amount plus whatever overcapture the programme's terms allow.
     */
    private Money $captureCeiling;

    /**
     * The live authorized amount: the base hold plus every increment, minus every reversal.
     * Deliberately separate from {@see self::$captureCeiling}, which adds the programme's
     * overcapture allowance on top — a capture tolerance, not extra hold. A reversal gives
     * back undrawn *hold*, so it must bound itself against this, not against the ceiling: a
     * non-zero allowance would otherwise let a reversal reach into hold that was never placed.
     * Set once the payment is authorized; nothing reads it before then, since a reversal and an
     * increment both require {@see PaymentLifecycle::holdIsDrawable()}, which is only true from
     * a state this attempt cannot reach without first being authorized.
     */
    private Money $authorizedAmount;

    /**
     * The terms of the hold, once one has been placed. Null for the families that never
     * authorize, where nothing can have released a hold and the hold gate is vacuous.
     */
    private ?AuthorizationTerms $terms = null;

    private Money $capturedTotal;

    /**
     * Whether any dispute has ever been raised against this attempt. Not a state test: a
     * dispute fee is charged whether the claim is won or lost, and commonly arrives after the
     * claim has ended, so the fee guard needs the *history* rather than the current state.
     */
    private bool $hasBeenDisputed = false;

    /** @var Option<OrderId> */
    private Option $orderId;

    /** @var Option<PaymentMethodToken> */
    private Option $paymentMethod;

    /** @var Option<StoredCredential> */
    private Option $storedCredential;

    /** The network's id for this transaction, once the scheme has issued one. */
    private ?ExternalRef $networkTransaction = null;

    private ?MandateReference $mandate = null;

    private ?GatewayError $failure = null;

    /** The settled state a dispute was raised from, restored on resolution. */
    private ?PaymentState $disputedFrom = null;

    /** @var array<string, true> processed gateway event id => seen */
    private array $processedGatewayEvents = [];

    public static function initiate(InitiatePayment $command): self
    {
        $command->paymentMethod->inspect(static fn(PaymentMethodToken $method) => PaymentProviderPolicy::assertMethodProviderMatches(
            $command->provider,
            $method->ref->provider,
        ));

        PaymentPolicy::assertStoredCredentialFitsTheFamily($command->family, $command->storedCredential->isSome());

        $payment = new self($command->paymentId);
        $payment->recordThat(
            new PaymentInitiated(
                $command->family,
                $command->amount,
                $command->provider,
                $command->orderId,
                $command->paymentMethod,
                $command->storedCredential,
            ),
        );

        return $payment;
    }

    public function requireAction(ExternalRef $reference): void
    {
        PaymentPolicy::assertCanRequireAction($this->provider, $reference->provider, $this->family, $this->state);

        $this->recordThat(new PaymentActionRequired($reference));
    }

    public function authorize(Money $authorizedAmount, AuthorizationTerms $terms, ExternalRef $authorization): void
    {
        PaymentPolicy::assertCanAuthorize(
            $this->provider,
            $authorization->provider,
            $this->amount,
            $this->family,
            $this->state,
            $authorizedAmount,
            $terms,
        );

        $this->recordThat(new PaymentAuthorized($authorizedAmount, $terms, $authorization));
    }

    public function incrementAuthorization(Money $additionalAmount, ExternalRef $authorization): void
    {
        PaymentPolicy::assertCanIncrementAuthorization(
            $this->provider,
            $authorization->provider,
            $this->amount,
            $this->state,
            $this->holdSurvivesPartialCapture(),
            $additionalAmount,
        );

        $this->recordThat(new PaymentAuthorizationIncremented($additionalAmount, $authorization));
    }

    public function reverseAuthorization(Money $amount, ExternalRef $authorization): void
    {
        PaymentPolicy::assertCanReverseAuthorization(
            $this->provider,
            $authorization->provider,
            $this->amount,
            $this->state,
            $this->holdSurvivesPartialCapture(),
            $this->capturedTotal,
            $this->authorizedAmount,
            $amount,
        );

        $this->recordThat(new PaymentAuthorizationReversed($amount, $authorization));
    }

    public function requestCapture(Money $amount): void
    {
        PaymentPolicy::assertCanRequestCapture(
            $this->amount,
            $this->state,
            $this->capturedTotal,
            $this->captureCeiling,
            $this->holdSurvivesPartialCapture(),
            $amount,
        );

        $this->recordThat(new PaymentCaptureRequested($amount));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function capture(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void
    {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertCanCapture(
            $this->provider,
            $reference->provider,
            $this->amount,
            $this->family,
            $this->state,
            $this->capturedTotal,
            $this->captureCeiling,
            $this->holdSurvivesPartialCapture(),
            $amount,
        );

        $this->recordThat(new PaymentCaptured($amount, $reference, $gatewayEventId, $occurredAt));
    }

    public function submit(ExternalRef $reference): void
    {
        PaymentPolicy::assertCanSubmit($this->provider, $reference->provider, $this->family, $this->state);

        $this->recordThat(new PaymentSubmitted($reference));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function confirm(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void
    {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertCanConfirm(
            $this->provider,
            $reference->provider,
            $this->amount,
            $this->family,
            $this->state,
            $this->capturedTotal,
            $this->captureCeiling,
            $amount,
        );

        $this->recordThat(new PaymentConfirmed($amount, $reference, $gatewayEventId, $occurredAt));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function fail(GatewayError $error, string $gatewayEventId): void
    {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertCanFail($this->provider, $error->provider, $this->family, $this->state);

        $this->recordThat(new PaymentFailed($error, $gatewayEventId));
    }

    public function void(ExternalRef $authorization): void
    {
        PaymentPolicy::assertCanVoid($this->provider, $authorization->provider, $this->family, $this->state);

        $this->recordThat(new PaymentVoided($authorization));
    }

    public function expireAuthorization(Instant $expiredAt): void
    {
        PaymentPolicy::assertCanExpireAuthorization($this->family, $this->state);

        $this->recordThat(new PaymentAuthorizationExpired($expiredAt));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function dispute(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void
    {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertCanDispute(
            $this->provider,
            $reference->provider,
            $this->amount,
            $this->family,
            $this->state,
            $this->capturedTotal,
            $amount,
        );

        $this->recordThat(new PaymentDisputed($amount, $reference, $gatewayEventId, $occurredAt));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function resolveDispute(DisputeOutcome $outcome, string $gatewayEventId): void
    {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertCanResolveDispute($this->state);

        $this->recordThat(new PaymentDisputeResolved($outcome, $gatewayEventId));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function chargeDisputeFee(
        Money $fee,
        ExternalRef $reference,
        string $gatewayEventId,
        Instant $occurredAt,
    ): void {
        if ($this->alreadyProcessed($gatewayEventId)) {
            return;
        }

        PaymentPolicy::assertDisputeFeeCanBeCharged(
            $this->provider,
            $reference->provider,
            $this->hasBeenDisputed,
            $fee,
        );

        $this->recordThat(new PaymentDisputeFeeCharged($fee, $reference, $gatewayEventId, $occurredAt));
    }

    public function recordNetworkTransaction(ExternalRef $networkTransaction): void
    {
        PaymentPolicy::assertNetworkTransactionCanBeRecorded(
            $this->provider,
            $networkTransaction->provider,
            $this->family,
            $this->state,
            $this->networkTransaction !== null,
        );

        $this->recordThat(new PaymentNetworkTransactionRecorded($networkTransaction));
    }

    public function attachMandateReference(MandateReference $mandate): void
    {
        PaymentPolicy::assertMandateCanBeAttached(
            $this->provider,
            $mandate->ref->provider,
            $this->state,
            $this->mandate !== null,
        );

        $this->recordThat(new MandateReferenceAttached($mandate));
    }

    public function revokeMandate(): void
    {
        PaymentPolicy::assertMandateCanBeRevoked($this->mandate !== null);

        $this->recordThat(new MandateRevoked());
    }

    public function state(): PaymentState
    {
        return $this->state;
    }

    public function family(): MethodFamily
    {
        return $this->family;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function capturedTotal(): Money
    {
        return $this->capturedTotal;
    }

    /**
     * @return Option<OrderId>
     */
    public function orderId(): Option
    {
        return $this->orderId;
    }

    /**
     * @return Option<MandateReference>
     */
    public function mandate(): Option
    {
        return Option::from($this->mandate);
    }

    /**
     * @return Option<PaymentMethodToken>
     */
    public function paymentMethod(): Option
    {
        return $this->paymentMethod;
    }

    /**
     * @return Option<StoredCredential>
     */
    public function storedCredential(): Option
    {
        return $this->storedCredential;
    }

    /**
     * @return Option<ExternalRef>
     */
    public function networkTransaction(): Option
    {
        return Option::from($this->networkTransaction);
    }

    /**
     * @return Option<GatewayError>
     */
    public function failure(): Option
    {
        return Option::from($this->failure);
    }

    /**
     * Whether a further capture may still draw on the hold.
     *
     * True when no hold was ever placed: the families that never authorize cannot have had one
     * released, and their transition table refuses a second capture anyway, so the gate is
     * vacuous for them rather than permissive.
     */
    private function holdSurvivesPartialCapture(): bool
    {
        return $this->terms === null || $this->terms->holdSurvivesPartialCapture;
    }

    private function alreadyProcessed(string $gatewayEventId): bool
    {
        return Iter\contains_key($this->processedGatewayEvents, $gatewayEventId);
    }

    protected function applyPaymentInitiated(PaymentInitiated $event): void
    {
        $this->state = PaymentState::Initiated;
        $this->family = $event->family;
        $this->provider = $event->provider;
        $this->amount = $event->amount;
        $this->captureCeiling = $event->amount;
        $this->capturedTotal = Money::zero($event->amount->getCurrency());
        $this->orderId = $event->orderId;
        $this->paymentMethod = $event->paymentMethod;
        $this->storedCredential = $event->storedCredential;
    }

    protected function applyPaymentActionRequired(PaymentActionRequired $event): void
    {
        $this->state = PaymentState::RequiresAction;
    }

    protected function applyPaymentAuthorized(PaymentAuthorized $event): void
    {
        $this->state = PaymentState::Authorized;
        $this->terms = $event->terms;
        $this->authorizedAmount = $event->authorizedAmount;
        $this->captureCeiling = $event->terms->ceilingFor($event->authorizedAmount);
    }

    protected function applyPaymentAuthorizationIncremented(PaymentAuthorizationIncremented $event): void
    {
        // Additive, and both the hold and the ceiling move: raising a hold draws nothing, so
        // the attempt's state and captured total are untouched.
        $this->authorizedAmount = $this->authorizedAmount->plus($event->additionalAmount);
        $this->captureCeiling = $this->captureCeiling->plus($event->additionalAmount);
    }

    protected function applyPaymentAuthorizationReversed(PaymentAuthorizationReversed $event): void
    {
        // The guard keeps the reversal inside the undrawn part of the hold, so neither can ever
        // fall below what has already been captured.
        $this->authorizedAmount = $this->authorizedAmount->minus($event->amount);
        $this->captureCeiling = $this->captureCeiling->minus($event->amount);
    }

    protected function applyPaymentCaptureRequested(PaymentCaptureRequested $event): void
    {
        // The capture instruction is recorded for audit; the money-movement is
        // confirmed by PaymentCaptured, so this does not change state.
    }

    protected function applyPaymentCaptured(PaymentCaptured $event): void
    {
        $this->state = PaymentState::Captured;
        $this->capturedTotal = $this->capturedTotal->plus($event->amount);
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentSubmitted(PaymentSubmitted $event): void
    {
        $this->state = PaymentState::Submitted;
    }

    protected function applyPaymentConfirmed(PaymentConfirmed $event): void
    {
        $this->state = PaymentState::Confirmed;
        $this->capturedTotal = $this->capturedTotal->plus($event->amount);
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentFailed(PaymentFailed $event): void
    {
        $this->state = PaymentState::Failed;
        $this->failure = $event->error;
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentVoided(PaymentVoided $event): void
    {
        $this->state = PaymentState::Voided;
    }

    protected function applyPaymentAuthorizationExpired(PaymentAuthorizationExpired $event): void
    {
        $this->state = PaymentState::AuthorizationExpired;
    }

    protected function applyPaymentDisputed(PaymentDisputed $event): void
    {
        $this->disputedFrom = $this->state;
        $this->state = PaymentState::Disputed;
        $this->hasBeenDisputed = true;
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentDisputeResolved(PaymentDisputeResolved $event): void
    {
        if ($this->disputedFrom === null) {
            throw new LogicException('Payment stream is corrupt: a dispute was resolved without a recorded origin.');
        }

        $this->state = PaymentLifecycle::stateAfterResolution($event->outcome, $this->disputedFrom);
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentDisputeFeeCharged(PaymentDisputeFeeCharged $event): void
    {
        // No state change by design: the fee is a cost the scheme levies for the dispute
        // having happened, not a step in the attempt's lifecycle. Only the dedup record moves,
        // so a redelivered fee webhook cannot double-charge.
        $this->processedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyPaymentNetworkTransactionRecorded(PaymentNetworkTransactionRecorded $event): void
    {
        // A credential the attempt was issued, not a step it took, so no state moves.
        $this->networkTransaction = $event->networkTransaction;
    }

    protected function applyMandateReferenceAttached(MandateReferenceAttached $event): void
    {
        $this->mandate = $event->mandate;
    }

    protected function applyMandateRevoked(MandateRevoked $event): void
    {
        $this->mandate = null;
    }
}
