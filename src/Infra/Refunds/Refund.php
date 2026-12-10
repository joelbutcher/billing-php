<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundAggregateRoot;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Core\Refunds\RefundLifecycle;
use JoelButcher\Billing\Core\Refunds\RefundTaxPolicy;
use JoelButcher\Billing\Core\Refunds\RefundTransactionFactory;
use LogicException;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * The concrete EventSauce aggregate root for a Refund. The `request()` factory
 * guards the request invariants — a positive amount within the charge's refundable
 * remaining, and any tax it states within the reversed line's position
 * ({@see RefundTaxPolicy}) — the command methods guard the lifecycle state machine via
 * {@see RefundLifecycle}, and apply* methods mutate state. The single
 * {@see Transaction} a succeeded refund yields is built by the pure
 * {@see RefundTransactionFactory}.
 *
 * Every refund passes through here, whichever way the money goes, including a
 * refund to the customer's stored balance. That is what makes the cumulative cap
 * hold: crediting the balance directly would leave no refund record and never move
 * the charge's already-refunded total, so the cap could be walked around by
 * choosing the other destination.
 *
 * The route is what decides how the refund settles. A gateway refund is an
 * instruction and must be acknowledged before it can succeed; a balance refund
 * instructs nobody, so it settles straight out of `Requested`. Both decisions live
 * in {@see RefundLifecycle}, not in these guards.
 */
final class Refund implements RefundAggregateRoot
{
    /** @use AggregateRootBehaviour<RefundId> */
    use AggregateRootBehaviour;

    private RefundState $state;

    private RefundRoute $route;

    private RefundedCharge $charge;

    private Money $amount;

    /** @var list<TaxTotal> */
    private array $taxes = [];

    private ?ExternalRef $gatewayRefundRef = null;

    private ?TransactionId $transactionId = null;

    private ?Instant $occurredAt = null;

    private ?TransactionId $reversalId = null;

    private ?Instant $reversedAt = null;

    /**
     * @return Result<self, RefundRejection>
     */
    public static function request(RequestRefund $command): Result
    {
        if (!$command->refundability->permits($command->amount)) {
            return Err(RefundRejection::exceedsRefundable());
        }

        $taxRefusal = RefundTaxPolicy::refusal($command->amount, $command->taxes, $command->position);

        if ($taxRefusal->isSome()) {
            return Err($taxRefusal->unwrap());
        }

        $refund = new self($command->refundId);
        $refund->recordThat(
            new RefundRequested(
                $command->charge,
                $command->amount,
                $command->reason,
                $command->route,
                $command->line,
                $command->taxes,
            ),
        );

        return Ok($refund);
    }

    public function submitToGateway(GatewayAck $ack): void
    {
        if (RefundLifecycle::alreadyRecorded($this->gatewayRefundRef, $ack->ref)) {
            return;
        }

        $this->transitionTo(RefundState::SubmittedToGateway, 'submit to the gateway');

        $this->recordThat(new RefundSubmittedToGateway($ack->ref, $ack->acknowledgedAt));
    }

    public function succeed(TransactionId $transactionId, Instant $occurredAt): void
    {
        $this->transitionTo(RefundState::Succeeded, 'mark succeeded');

        $this->recordThat(new RefundSucceeded($transactionId, $occurredAt));
    }

    public function succeedFromGateway(
        ExternalRef $providerRef,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): void {
        if ($this->route->destination !== RefundDestination::Gateway) {
            throw new DomainException('A refund to the customer balance has no provider to report its success.');
        }

        // A success the refund already recorded changes nothing, including after the provider
        // has since reversed it: the success is still a fact in its history.
        if (
            ($this->state === RefundState::Succeeded || $this->state === RefundState::Reversed)
            && RefundLifecycle::alreadyRecorded($this->gatewayRefundRef, $providerRef)
        ) {
            return;
        }

        if (
            $this->gatewayRefundRef !== null
            && !RefundLifecycle::alreadyRecorded($this->gatewayRefundRef, $providerRef)
        ) {
            throw new DomainException(
                "The provider's report names provider refund {$this->describe($providerRef)}, but this refund was "
                . "acknowledged as {$this->describe($this->gatewayRefundRef)}.",
            );
        }

        if ($this->state === RefundState::Requested) {
            $this->transitionTo(RefundState::SubmittedToGateway, 'submit to the gateway');
            $this->recordThat(new RefundSubmittedToGateway($providerRef, $occurredAt));
        }

        $this->transitionTo(RefundState::Succeeded, 'mark succeeded');
        $this->recordThat(new RefundSucceeded($transactionId, $occurredAt));
    }

    public function fail(GatewayError $error, Instant $failedAt): void
    {
        $this->transitionTo(RefundState::Failed, 'mark failed');

        $this->recordThat(new RefundFailed($error, $failedAt));
    }

    public function reverse(GatewayError $error, TransactionId $transactionId, Instant $reversedAt): void
    {
        $this->transitionTo(RefundState::Reversed, 'reverse');

        $this->recordThat(new RefundReversed($transactionId, $error, $reversedAt));
    }

    public function state(): RefundState
    {
        return $this->state;
    }

    public function producedTransaction(): Option
    {
        if ($this->state !== RefundState::Succeeded && $this->state !== RefundState::Reversed) {
            return None();
        }

        if ($this->transactionId === null || $this->occurredAt === null) {
            throw new LogicException('A succeeded refund must carry its transaction identity and timestamp.');
        }

        return Some(RefundTransactionFactory::forSucceededRefund(
            $this->aggregateRootId(),
            $this->route->destination,
            $this->charge->chargeReference,
            $this->amount,
            $this->transactionId,
            $this->occurredAt,
            $this->taxes,
        ));
    }

    public function reversalTransaction(): Option
    {
        if ($this->reversalId === null || $this->reversedAt === null) {
            return None();
        }

        return Some(RefundTransactionFactory::forReversedRefund(
            $this->aggregateRootId(),
            $this->charge->chargeReference,
            $this->amount,
            $this->reversalId,
            $this->reversedAt,
            $this->taxes,
        ));
    }

    /**
     * A reference in full, since two references differ when any of provider, type
     * or id does, and naming only the id would hide which.
     */
    private function describe(ExternalRef $ref): string
    {
        return "{$ref->provider->value}/{$ref->type}/{$ref->id}";
    }

    private function transitionTo(RefundState $to, string $verb): void
    {
        if (!RefundLifecycle::canTransition($this->route->destination, $this->state, $to)) {
            throw new DomainException(
                "Cannot {$verb} a refund to {$this->route->destination->value} in the {$this->state->value} state.",
            );
        }
    }

    protected function applyRefundRequested(RefundRequested $event): void
    {
        $this->state = RefundState::Requested;
        $this->route = $event->route;
        $this->charge = $event->charge;
        $this->amount = $event->amount;
        $this->taxes = $event->taxes;
    }

    protected function applyRefundSubmittedToGateway(RefundSubmittedToGateway $event): void
    {
        $this->state = RefundState::SubmittedToGateway;
        $this->gatewayRefundRef = $event->gatewayRefundRef;
    }

    protected function applyRefundSucceeded(RefundSucceeded $event): void
    {
        $this->state = RefundState::Succeeded;
        $this->transactionId = $event->transactionId;
        $this->occurredAt = $event->occurredAt;
    }

    protected function applyRefundFailed(RefundFailed $event): void
    {
        $this->state = RefundState::Failed;
    }

    protected function applyRefundReversed(RefundReversed $event): void
    {
        $this->state = RefundState::Reversed;
        $this->reversalId = $event->transactionId;
        $this->reversedAt = $event->reversedAt;
    }
}
