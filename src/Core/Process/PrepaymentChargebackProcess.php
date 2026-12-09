<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackPhase;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecoverChargeback;
use JoelButcher\Billing\Core\CustomerBalance\Command\RestoreChargebackRecovery;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\Notification\OverlappingTopUpClaimEscalated;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\PaymentDisputeClosed;
use JoelButcher\Billing\Core\Process\Notification\TopUpClaimAwaitingBalanceEscalated;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that follows disputes on one top-up: a payment that funds no order and is
 * credited to the customer's balance instead.
 *
 * A top-up has no allocation to reverse, so {@see ChargebackProcess} never starts for
 * one. This saga does three things instead when the scheme takes the money back:
 *
 * - raises {@see PaymentChargedBack} at once, naming no order and reversing nothing,
 *   which is the shape that notification already has for a chargeback with nothing
 *   reversible;
 * - commands {@see RecoverChargeback} on the balance the top-up funded. The balance
 *   gives up what it still holds and records the rest as owed by the customer, so the
 *   balance never goes negative;
 * - on a won dispute, commands {@see RestoreChargebackRecovery}, which gives that back
 *   and clears what was owed, then raises {@see PaymentDisputeClosed}. On a loss it
 *   raises {@see PaymentDisputeClosed} as soon as the recovery is acknowledged.
 *
 * One instance per payment, scoped by payment id. It knows the balance from the
 * prepayment credit that names this payment ({@see \JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin::prepaymentFor()}),
 * so credit a top-up that way, carrying the payment's correlation id onto the credit.
 * A claim that arrives before that credit waits for it, and a credit that arrives before the
 * payment's own facts is remembered until they show the payment is a top-up. A later claim
 * that arrives while an earlier episode still awaits the balance is raised at once and waits
 * its turn, so a backlog on the balance side never loses a claim. A claim made while an
 * earlier one is still unresolved, which the Payment lifecycle never produces, is not taken
 * on: it raises {@see OverlappingTopUpClaimEscalated} instead. A claim resolved while the
 * balance is still unknown raises {@see TopUpClaimAwaitingBalanceEscalated}; such an episode
 * waits for the credit and never closes on its own.
 *
 * Acknowledgements are matched by content: a recovery names its payment and the
 * scheme's dispute id, and the balance records at most one per dispute, so no other
 * fact can look like this saga's own.
 */
final class PrepaymentChargebackProcess implements ProcessManager
{
    private PrepaymentChargebackState $state;

    private ?ProcessReaction $reaction = null;

    public function __construct(?PrepaymentChargebackState $state = null)
    {
        $this->state = $state ?? PrepaymentChargebackState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('prepayment_chargeback');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
            BalanceCredited::class => MessageHeaders::CORRELATION_ID,
            PaymentDisputed::class => MessageHeaders::CORRELATION_ID,
            PaymentDisputeResolved::class => MessageHeaders::CORRELATION_ID,
            BalanceChargebackRecovered::class => MessageHeaders::CORRELATION_ID,
            BalanceChargebackRecoveryRestored::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /**
     * One top-up is one process, scoped by payment id. Payment facts address their own
     * stream; balance facts name the payment they are about, and a credit that names no
     * payment reaches nothing.
     */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        if (
            $payload instanceof PaymentInitiated
            || $payload instanceof PaymentDisputed
            || $payload instanceof PaymentDisputeResolved
        ) {
            return PaymentCollectionRouting::toPayment($message);
        }

        if ($payload instanceof BalanceChargebackRecovered || $payload instanceof BalanceChargebackRecoveryRestored) {
            return ProcessRoute::scopes($payload->payment->value);
        }

        if ($payload instanceof BalanceCredited) {
            return $payload->origin->payment->mapOrElse(
                static fn(): ProcessRoute => ProcessRoute::none(),
                static fn(PaymentId $payment): ProcessRoute => ProcessRoute::scopes($payment->value),
            );
        }

        return ProcessRoute::none();
    }

    /**
     * Never any: the balance decides how much of a claim it covers, so nothing here needs
     * a read-side answer.
     *
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        return None();
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $event = $input->eventId();

        // Every episode guard is cleared when an episode ends, so a delayed redelivery of an
        // earlier episode's dispute would fit a later one perfectly. Only the envelope's
        // identity, remembered for the life of the process, tells them apart.
        if ($this->state->hasHandled($event)) {
            return;
        }

        $before = $this->state;
        $this->advance($input, $input->message->payload());

        if ($this->state !== $before || !$this->reaction()->isEmpty()) {
            $this->state = $this->state->handled($event);
        }
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet, so it has decided nothing.');
        }

        return $this->reaction;
    }

    /**
     * Always false. A won dispute leaves the payment open to another claim, and the
     * lifetime record of handled messages is what keeps a delayed redelivery from opening
     * a phantom episode, so the process is never torn down.
     */
    public function isComplete(): bool
    {
        return false;
    }

    public function state(): PrepaymentChargebackState
    {
        return $this->state;
    }

    /**
     * Route one message to the handler that owns it. The arms are mutually exclusive, so
     * the chain is a dispatch, and {@see self::handle()} always reaches its bookkeeping.
     */
    private function advance(ProcessInput $input, object $payload): void
    {
        if ($payload instanceof PaymentInitiated) {
            $this->watch($input, $payload);
        } elseif ($payload instanceof BalanceCredited) {
            $this->learnBalance($input, $payload);
        } elseif ($payload instanceof PaymentDisputed) {
            $this->claim($input, $payload);
        } elseif ($payload instanceof BalanceChargebackRecovered) {
            $this->acknowledgeRecovery($input, $payload);
        } elseif ($payload instanceof PaymentDisputeResolved) {
            $this->resolve($input, $payload);
        } elseif ($payload instanceof BalanceChargebackRecoveryRestored) {
            $this->acknowledgeRestoration($input, $payload);
        }
    }

    /** A payment that names no order is a top-up. A payment that funds an order is never one. */
    private function watch(ProcessInput $input, PaymentInitiated $initiated): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);

        if (
            $this->state->phase !== PrepaymentChargebackPhase::Unstarted
            || $payment === null
            || $initiated->orderId->isSome()
        ) {
            return;
        }

        $this->state = $this->state->watching($payment);
    }

    /**
     * The top-up was credited to a balance. The first such credit names the balance any
     * recovery is taken from, and a claim already waiting for it is recovered now.
     */
    private function learnBalance(ProcessInput $input, BalanceCredited $credited): void
    {
        $stream = $input->message->aggregateRootId();

        if (
            !$stream instanceof CustomerBalanceId
            || $this->state->balance->isSome()
            || !self::namesThisScope($input, $credited->origin->payment)
        ) {
            return;
        }

        // Remembered even before `billing.payment.initiated` says this is a top-up: the balance's facts
        // and the payment's are ordered only within their own streams, so the credit can arrive
        // first. A balance remembered for a payment that turns out to fund an order is never used.
        $this->state = $this->state->funded($stream);

        if ($this->state->phase === PrepaymentChargebackPhase::AwaitingBalance) {
            $this->commandRecovery();
        }
    }

    /**
     * The scheme took the money back. Nothing was allocated, so there is nothing to wait
     * for before saying so; the recovery from the balance follows.
     */
    private function claim(ProcessInput $input, PaymentDisputed $disputed): void
    {
        $payment = PaymentCollectionRouting::addressedPayment($input);

        // Only a watched top-up. A dispute on a payment that funds an order belongs to
        // ChargebackProcess. The same claim already open or waiting is a redelivery.
        if (
            $payment === null
            || $this->state->phase === PrepaymentChargebackPhase::Unstarted
            || $this->state->hasClaimed($disputed->gatewayEventId)
        ) {
            return;
        }

        // A resolution names no dispute, so it is matched to the most recent claim, and that is
        // only sound while each claim is resolved before the next one is made. The Payment
        // lifecycle guarantees it: a disputed payment cannot be disputed again until resolved,
        // and its facts arrive in order. A claim made while an earlier one is unresolved would
        // break that. It is not taken on, so no win or loss can be credited to the wrong
        // claim, and it is escalated so that it cannot pass unnoticed.
        if ($this->state->phase !== PrepaymentChargebackPhase::Watching && !$this->state->latestIsResolved()) {
            $this->reaction = $this->reaction()->withNotification(
                new OverlappingTopUpClaimEscalated(
                    $payment,
                    $disputed->gatewayEventId,
                    $disputed->amount,
                    $disputed->occurredAt,
                    $this->state->latestDispute()->expect('an unresolved claim is open'),
                    $input->eventId(),
                ),
            );

            return;
        }

        $this->reaction = $this->reaction()->withNotification(
            new PaymentChargedBack(
                $payment,
                [],
                $disputed->amount,
                Money::zero($disputed->amount->getCurrency()),
                $disputed->occurredAt,
            ),
        );

        // The payment's facts can run ahead of the balance's: a dispute can be won and the
        // payment disputed again before the balance has acknowledged the last episode. The
        // money has gone either way, so the claim is raised now and waits its turn.
        if ($this->state->phase !== PrepaymentChargebackPhase::Watching) {
            $this->state = $this->state->queue($disputed->amount, $disputed->gatewayEventId);

            return;
        }

        $this->state = $this->state->claimed($disputed->amount, $disputed->gatewayEventId);

        if ($this->state->balance->isSome()) {
            $this->commandRecovery();
        }
    }

    private function acknowledgeRecovery(ProcessInput $input, BalanceChargebackRecovered $recovered): void
    {
        if (
            $this->state->phase !== PrepaymentChargebackPhase::Recovering
            || !$this->isThisEpisode($input, $recovered->payment, $recovered->dispute)
        ) {
            return;
        }

        $this->state = $this->state->recovered();
        $this->concludeIfResolved();
    }

    /**
     * The scheme decided. Remembered, and acted on once the recovery is acknowledged,
     * whichever of the two arrives first.
     */
    private function resolve(ProcessInput $input, PaymentDisputeResolved $resolved): void
    {
        if (
            PaymentCollectionRouting::addressedPayment($input) === null
            || $this->state->claim->isNone()
            || $this->state->latestIsResolved()
        ) {
            return;
        }

        // A resolution belongs to the most recent claim, which may be one still waiting.
        $this->state = $this->state->resolveLatest($resolved->outcome, $resolved->gatewayEventId);

        // The scheme has decided, but with no balance known the claim can be neither recovered
        // nor closed. It keeps waiting, because the credit may be late, but it must not wait
        // unnoticed.
        if ($this->state->phase === PrepaymentChargebackPhase::AwaitingBalance) {
            $this->reaction = $this->reaction()->withNotification(
                new TopUpClaimAwaitingBalanceEscalated(
                    $this->payment(),
                    $this->state->latestDispute()->expect('a resolved claim is open'),
                    $resolved->outcome,
                    $resolved->gatewayEventId,
                    $input->eventId(),
                ),
            );
        }

        // Only an episode whose recovery has landed concludes; one still waiting does not.
        $this->concludeIfResolved();
    }

    /**
     * End the episode the way the scheme decided, once the balance has recorded the
     * recovery. A loss leaves the recovery standing. A win undoes it, and the episode ends
     * when the balance acknowledges that.
     */
    private function concludeIfResolved(): void
    {
        if ($this->state->phase !== PrepaymentChargebackPhase::Recovered || $this->state->resolution->isNone()) {
            return;
        }

        if ($this->state->outcome->isSomeAnd(
            static fn(DisputeOutcome $outcome): bool => $outcome === DisputeOutcome::Lost,
        )) {
            $this->closeEpisode();

            return;
        }

        $balance = $this->balance();

        $this->reaction = $this->reaction()->withCommand(
            $balance,
            new RestoreChargebackRecovery($balance, $this->payment(), $this->dispute()),
        );
        $this->state = $this->state->restoring();
    }

    private function acknowledgeRestoration(ProcessInput $input, BalanceChargebackRecoveryRestored $restored): void
    {
        if (
            $this->state->phase !== PrepaymentChargebackPhase::Restoring
            || !$this->isThisEpisode($input, $restored->payment, $restored->dispute)
        ) {
            return;
        }

        $this->closeEpisode();
    }

    private function commandRecovery(): void
    {
        $balance = $this->balance();

        $this->reaction = $this->reaction()->withCommand(
            $balance,
            new RecoverChargeback(
                $balance,
                $this->payment(),
                $this->dispute(),
                $this->state->claim->expect('a recovery is only commanded for an open claim'),
            ),
        );
        $this->state = $this->state->recovering();
    }

    private function closeEpisode(): void
    {
        $this->reaction = $this->reaction()->withNotification(
            new PaymentDisputeClosed(
                $this->payment(),
                [],
                $this->state->resolution->expect('an episode only closes once the scheme has resolved it'),
                $this->state->outcome->expect('an episode only closes once the scheme has decided which way'),
            ),
        );
        $this->state = $this->state->episodeClosed();

        // A claim that arrived while this episode was open starts now. Every closed episode
        // was recovered from a known balance, so its recovery can be commanded at once.
        if ($this->state->queued !== []) {
            $this->state = $this->state->nextQueued();
            $this->commandRecovery();
        }
    }

    /**
     * A balance fact belongs to this episode only when it was recorded on the balance this
     * saga commanded and names this payment and this claim.
     */
    private function isThisEpisode(ProcessInput $input, PaymentId $payment, string $dispute): bool
    {
        $stream = $input->message->aggregateRootId();

        return (
            $stream instanceof CustomerBalanceId
            && $this->balance()->equals($stream)
            && $this->payment()->equals($payment)
            && $this->dispute() === $dispute
        );
    }

    /**
     * True when a balance fact names the payment this instance is scoped to.
     *
     * @param Option<PaymentId> $named
     */
    private static function namesThisScope(ProcessInput $input, Option $named): bool
    {
        return $named->isSomeAnd(static fn(PaymentId $credited): bool => $input
            ->scope()
            ->isSomeAnd(static fn(string $scope): bool => $credited->value === $scope));
    }

    private function payment(): PaymentId
    {
        return $this->state->payment->expect('a top-up saga with an open claim knows its payment');
    }

    private function balance(): CustomerBalanceId
    {
        return $this->state->balance->expect('a recovery is only commanded once the balance is known');
    }

    /**
     * @return non-empty-string
     */
    private function dispute(): string
    {
        return $this->state->dispute->expect('an open claim records its dispute');
    }
}
