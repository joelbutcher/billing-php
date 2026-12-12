<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

/**
 * Domain-facing aggregate-root contract for a Payment attempt. Extends
 * EventSauce's {@see AggregateRoot}; the concrete EventSourced root under Infra
 * supplies the lifecycle plumbing and enforces the {@see MethodFamily} legal
 * transition tables ({@see \JoelButcher\Billing\Core\Payments\PaymentLifecycle}).
 *
 * Method families reach these command methods selectively — an instant charge
 * never authorizes, a mandate collection never captures — and illegal calls are
 * rejected by the family-aware guard, not represented here. New attempts are
 * created via the concrete root's `initiate()` factory.
 *
 * Gateway declines/failures are recorded state carrying a provider-neutral
 * {@see GatewayError} (never thrown). Every method fed by an at-least-once
 * gateway webhook takes the provider's event id and is idempotent: a redelivered
 * id records nothing.
 *
 * @extends AggregateRoot<PaymentId>
 */
interface PaymentAggregateRoot extends AggregateRoot
{
    /** Payer action needed (3DS/redirect/mandate setup) — carries the gateway's action reference. */
    public function requireAction(ExternalRef $reference): void;

    /**
     * Authorization hold placed (auth/capture family); fixes the capturable ceiling at the
     * authorized amount plus the terms' overcapture allowance.
     *
     * The {@see AuthorizationTerms} are supplied by the caller rather than assumed, because
     * whether the residual hold survives a partial capture — and how far above the hold a
     * capture may go — belongs to the acquirer and the card programme. Only an adapter knows
     * them, and the alternative is the domain branching on a provider name.
     */
    public function authorize(Money $authorizedAmount, AuthorizationTerms $terms, ExternalRef $authorization): void;

    /**
     * Raise a live hold by a further amount — the hotel, car-hire and fuel cases, where the
     * estimate was placed before the total was known. Additive: names what to add, never the new
     * total, so a run of increments rebuilds the ceiling on replay.
     *
     * Needs a hold that is still there. In a single-capture programme the first capture released
     * it, and a further charge is then a fresh attempt rather than a bigger hold.
     */
    public function incrementAuthorization(Money $additionalAmount, ExternalRef $authorization): void;

    /**
     * Hand back part of a hold without ending the attempt — the residual after a partial capture
     * goes back to the cardholder's available balance instead of sitting on it until the
     * authorization lapses.
     *
     * Distinct from {@see self::void()}, which releases the whole hold and is terminal. Only the
     * undrawn part can be given back: reaching into money that has already moved would be a
     * refund, which belongs to the Refunds context.
     */
    public function reverseAuthorization(Money $amount, ExternalRef $authorization): void;

    /** Outbound intent to capture an authorized hold (full or partial). */
    public function requestCapture(Money $amount): void;

    /**
     * Gateway-confirmed capture of (part of) the amount — the money-movement that mints a Charge.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function capture(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void;

    /** Direct-debit collection submitted to the scheme (ack only — confirmation arrives later). */
    public function submit(ExternalRef $reference): void;

    /**
     * Scheme-confirmed collection (mandate family) — mints a Charge like a capture.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function confirm(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void;

    /**
     * Record a decline/failure as a value carrying the provider-neutral error code.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function fail(GatewayError $error, string $gatewayEventId): void;

    /** Void an authorization before capture (auth/capture family). */
    public function void(ExternalRef $authorization): void;

    /** The authorization window lapsed unexercised (auth/capture family). */
    public function expireAuthorization(Instant $expiredAt): void;

    /**
     * A post-confirmation dispute/indemnity claim — mints a Chargeback, never rewrites history.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function dispute(Money $amount, ExternalRef $reference, string $gatewayEventId, Instant $occurredAt): void;

    /**
     * The scheme's decision on an open dispute.
     *
     * {@see DisputeOutcome::Won} restores the pre-dispute settled state; {@see
     * DisputeOutcome::Lost} ends the attempt at {@see PaymentState::DisputeLost} with the
     * money still reversed. The outcome is required rather than defaulted, because losing or
     * not contesting is the more common ending. Call this for a loss too: an attempt left
     * `Disputed` is indistinguishable from one still being fought.
     *
     * Whole, never partial: a scheme rules on a case, so this carries no amount. See
     * {@see \JoelButcher\Billing\Core\Payments\PaymentLifecycle::stateAfterResolution()}.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function resolveDispute(DisputeOutcome $outcome, string $gatewayEventId): void;

    /**
     * The scheme's fee for a dispute having been raised — charged whether it is won or lost,
     * and recordable once a dispute exists to charge it for, including after the dispute has
     * ended. Moves no state: a fee is a cost, not a step in the lifecycle. More than one may
     * land, because an escalated case is charged again at each stage.
     *
     * @param non-empty-string $gatewayEventId
     */
    public function chargeDisputeFee(
        Money $fee,
        ExternalRef $reference,
        string $gatewayEventId,
        Instant $occurredAt,
    ): void;

    /**
     * Record the network transaction id the scheme issued for this attempt.
     *
     * Every later merchant-initiated charge against the same stored credential has to reference
     * the transaction the credential was agreed in, so the initial attempt needs somewhere to keep
     * the id it was issued. Recordable once and never replaced, and only for the card families:
     * a direct debit has a scheme mandate, not a network transaction. Moves no state, but is
     * refused once the attempt has ended (declined, voided, expired or a lost dispute) — there is
     * nothing left for a future charge to chain to.
     */
    public function recordNetworkTransaction(ExternalRef $networkTransaction): void;

    /**
     * Attach a mandate reference as a gateway token. No active mandate may already be held, and
     * the attempt must not have already ended (declined, voided, expired or a lost dispute).
     */
    public function attachMandateReference(MandateReference $mandate): void;

    /** Revoke the currently held mandate token. */
    public function revokeMandate(): void;

    public function state(): PaymentState;

    public function family(): MethodFamily;

    /** The face amount the attempt was initiated for. */
    public function amount(): Money;

    /** The cumulative captured/confirmed amount (zero before any capture). */
    public function capturedTotal(): Money;

    /**
     * @return Option<OrderId> the order this payment funds, when not standalone
     */
    public function orderId(): Option;

    /**
     * @return Option<MandateReference> the active mandate token, when one is held
     */
    public function mandate(): Option;

    /**
     * @return Option<PaymentMethodToken> the instrument the attempt was initiated against
     */
    public function paymentMethod(): Option;

    /**
     * @return Option<StoredCredential> the scheme's stored-credential context, when the attempt carries one
     */
    public function storedCredential(): Option;

    /**
     * @return Option<ExternalRef> the network's id for this transaction, once the scheme has issued one
     */
    public function networkTransaction(): Option;

    /**
     * @return Option<GatewayError> the recorded decline, when the attempt failed
     */
    public function failure(): Option;
}
