<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackPhase;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\QueuedTopUpClaim;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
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
use JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(PrepaymentChargebackProcess::class)]
#[CoversClass(PrepaymentChargebackState::class)]
#[CoversClass(PrepaymentChargebackPhase::class)]
#[CoversClass(QueuedTopUpClaim::class)]
#[CoversClass(OverlappingTopUpClaimEscalated::class)]
#[CoversClass(TopUpClaimAwaitingBalanceEscalated::class)]
final class PrepaymentChargebackProcessTest extends TestCase
{
    private const string TYPE = 'prepayment_chargeback';

    private const string PAYMENT = 'payment-1';

    private const string BALANCE = 'balance-1';

    private const string DISPUTE = 'gw-dispute-1';

    private const int DISPUTED_AT = Delivery::DEFAULT_RECORDED_AT + 864_000;

    // --- Identity -----------------------------------------------------------

    #[Test]
    public function itIsStoredUnderItsPermanentProcessType(): void
    {
        self::assertSame('prepayment_chargeback', PrepaymentChargebackProcess::type()->value);
    }

    #[Test]
    public function itCorrelatesEverySubscribedEventOnTheCorrelationHeader(): void
    {
        self::assertSame(
            [
                PaymentInitiated::class => MessageHeaders::CORRELATION_ID,
                BalanceCredited::class => MessageHeaders::CORRELATION_ID,
                PaymentDisputed::class => MessageHeaders::CORRELATION_ID,
                PaymentDisputeResolved::class => MessageHeaders::CORRELATION_ID,
                BalanceChargebackRecovered::class => MessageHeaders::CORRELATION_ID,
                BalanceChargebackRecoveryRestored::class => MessageHeaders::CORRELATION_ID,
            ],
            PrepaymentChargebackProcess::correlateBy(),
        );
    }

    #[Test]
    public function itRoutesPaymentFactsToTheirOwnPayment(): void
    {
        foreach ([self::initiated(), self::dispute(), self::resolution(DisputeOutcome::Won)] as $payload) {
            $route = PrepaymentChargebackProcess::route(self::onPayment($payload, 'evt-r')->message);

            self::assertSame(ProcessRouteKind::Scoped, $route->kind);
            self::assertSame([self::PAYMENT], $route->scopes);
        }

        // A payment fact recorded on some other stream reaches nothing.
        self::assertSame(
            ProcessRouteKind::None,
            PrepaymentChargebackProcess::route(self::onBalance(self::dispute(), 'evt-r')->message)->kind,
        );
    }

    #[Test]
    public function itRoutesBalanceFactsByThePaymentTheyName(): void
    {
        foreach ([self::recovered(), self::restored(), self::topUpCredit()] as $payload) {
            $route = PrepaymentChargebackProcess::route(self::onBalance($payload, 'evt-r')->message);

            self::assertSame(ProcessRouteKind::Scoped, $route->kind);
            self::assertSame([self::PAYMENT], $route->scopes);
        }

        $unlinked = new BalanceCredited(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Prepayment));

        self::assertSame(
            ProcessRouteKind::None,
            PrepaymentChargebackProcess::route(self::onBalance($unlinked, 'evt-r')->message)->kind,
        );
        self::assertSame(
            ProcessRouteKind::None,
            PrepaymentChargebackProcess::route(self::onBalance(new stdClass(), 'evt-r')->message)->kind,
        );
    }

    #[Test]
    public function itNeverAsksForFacts(): void
    {
        self::assertTrue(self::fundedTopUp()->requires(self::onPayment(self::dispute(), 'evt-d')->message)->isNone());
    }

    #[Test]
    public function itHasDecidedNothingBeforeItHandlesAMessage(): void
    {
        $this->expectException(LogicException::class);

        new PrepaymentChargebackProcess()->reaction();
    }

    #[Test]
    public function itStartsFreshAndRebuildsAroundTheStateItIsGiven(): void
    {
        self::assertEquals(PrepaymentChargebackState::fresh(), new PrepaymentChargebackProcess()->state());

        $saved = self::fundedTopUp()->state();

        self::assertSame($saved, new PrepaymentChargebackProcess($saved)->state());
    }

    // --- Recognising a top-up ---------------------------------------------

    #[Test]
    public function aPaymentThatNamesNoOrderIsWatchedAsATopUp(): void
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onPayment(self::initiated(), 'evt-initiated'));

        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
        self::assertTrue(
            $process
                ->state()
                ->payment->isSomeAnd(static fn(PaymentId $payment): bool => $payment->equals(PaymentId::fromString(
                    self::PAYMENT,
                ))),
        );
        self::assertTrue($process->state()->hasHandled(EventId::fromString('evt-initiated')));
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aPaymentThatFundsAnOrderIsNeverATopUp(): void
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onPayment(self::initiated('order-1'), 'evt-initiated'));
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        self::assertEquals(PrepaymentChargebackState::fresh(), $process->state());
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aPaymentFactForAnotherPaymentIsNotThisProcesss(): void
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onPayment(self::initiated(), 'evt-initiated', scope: 'payment-2'));

        self::assertSame(PrepaymentChargebackPhase::Unstarted, $process->state()->phase);
    }

    #[Test]
    public function aSecondInitiationDoesNotReopenAnEpisode(): void
    {
        $process = self::disputedBeforeTheCredit();
        $process->handle(self::onPayment(self::initiated(), 'evt-initiated-again'));

        self::assertSame(PrepaymentChargebackPhase::AwaitingBalance, $process->state()->phase);
        self::assertTrue($process->state()->claim->isSome());
    }

    #[Test]
    public function theTopUpsCreditNamesTheBalanceToRecoverFrom(): void
    {
        $process = self::fundedTopUp();

        self::assertTrue(
            $process
                ->state()
                ->balance->isSomeAnd(static fn(
                    CustomerBalanceId $balance,
                ): bool => $balance->equals(CustomerBalanceId::fromString(self::BALANCE))),
        );
        self::assertTrue($process->state()->hasHandled(EventId::fromString('evt-credited')));
    }

    #[Test]
    public function aCreditThatNamesAnotherPaymentOrNoneIsIgnored(): void
    {
        $process = self::watchedTopUp();
        $process->handle(self::onBalance(
            new BalanceCredited(
                Money::of('20.00', 'GBP'),
                CreditOrigin::prepaymentFor(PaymentId::fromString('payment-2')),
            ),
            'evt-other',
        ));
        $process->handle(self::onBalance(
            new BalanceCredited(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill)),
            'evt-goodwill',
        ));

        self::assertTrue($process->state()->balance->isNone());
        self::assertEquals([EventId::fromString('evt-initiated')], $process->state()->handled);
    }

    #[Test]
    public function aCreditThatReachesTheSagaBeforeTheTopUpIsRememberedAndUsed(): void
    {
        // The balance's and the payment's facts are ordered only within their own streams.
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited'));

        self::assertSame(PrepaymentChargebackPhase::Unstarted, $process->state()->phase);
        self::assertTrue(
            $process
                ->state()
                ->balance->isSomeAnd(static fn(
                    CustomerBalanceId $balance,
                ): bool => $balance->equals(CustomerBalanceId::fromString(self::BALANCE))),
        );

        $process->handle(self::onPayment(self::initiated(), 'evt-initiated'));
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        self::assertRecoveryCommanded($process);
    }

    #[Test]
    public function anEarlyCreditForAnotherPaymentIsIgnored(): void
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onBalance(
            new BalanceCredited(
                Money::of('20.00', 'GBP'),
                CreditOrigin::prepaymentFor(PaymentId::fromString('payment-2')),
            ),
            'evt-credited',
        ));

        self::assertTrue($process->state()->balance->isNone());
        self::assertSame([], $process->state()->handled);
    }

    #[Test]
    public function aCreditOnAStreamThatIsNotABalanceIsIgnored(): void
    {
        $process = self::watchedTopUp();
        $process->handle(self::onPayment(self::topUpCredit(), 'evt-credited'));

        self::assertTrue($process->state()->balance->isNone());
    }

    #[Test]
    public function theFirstBalanceCreditedStaysTheOneToRecoverFrom(): void
    {
        $process = self::fundedTopUp();
        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited-again', balance: 'balance-2'));

        self::assertTrue(
            $process
                ->state()
                ->balance->isSomeAnd(static fn(
                    CustomerBalanceId $balance,
                ): bool => $balance->equals(CustomerBalanceId::fromString(self::BALANCE))),
        );
        self::assertTrue($process->reaction()->isEmpty());
    }

    // --- The claim ------------------------------------------------------------

    #[Test]
    public function aChargebackIsRaisedNamingNoOrderAndRecoveredFromTheBalance(): void
    {
        $process = self::fundedTopUp();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        $effects = $process->reaction()->effects();
        self::assertCount(2, $effects);

        $announced = $effects->at(0)->effect;
        self::assertInstanceOf(PaymentChargedBack::class, $announced);
        self::assertTrue($announced->payment->equals(PaymentId::fromString(self::PAYMENT)));
        self::assertSame([], $announced->orders);
        self::assertTrue($announced->disputed->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertTrue($announced->reversed->isZero());
        self::assertSame('GBP', $announced->reversed->getCurrency()->getCurrencyCode());
        self::assertTrue($announced->disputedAt->isEqualTo(Instant::of(self::DISPUTED_AT)));

        self::assertRecoveryCommanded($process);
        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
        self::assertTrue(
            $process
                ->state()
                ->claim->isSomeAnd(static fn(Money $claim): bool => $claim->isEqualTo(Money::of('20.00', 'GBP'))),
        );
    }

    #[Test]
    public function aClaimBeforeTheCreditIsRaisedAtOnceAndRecoveredWhenTheBalanceIsKnown(): void
    {
        $process = self::disputedBeforeTheCredit();

        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame([], $process->reaction()->commands());
        self::assertSame(PrepaymentChargebackPhase::AwaitingBalance, $process->state()->phase);

        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited'));

        self::assertSame([], $process->reaction()->notifications());
        self::assertRecoveryCommanded($process);
        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
    }

    #[Test]
    public function aCreditWithNoClaimWaitingCommandsNothing(): void
    {
        $process = self::watchedTopUp();
        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function aClaimOnAPaymentThatIsNotATopUpIsIgnored(): void
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->handled);
    }

    #[Test]
    public function aClaimAddressedToAnotherPaymentIsIgnored(): void
    {
        $process = self::fundedTopUp();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed', scope: 'payment-2'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function aRedeliveredClaimChangesNothing(): void
    {
        $process = self::recovering();
        $before = $process->state();

        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($before, $process->state());
    }

    #[Test]
    public function aLaterClaimWhileAnEpisodeIsOpenIsRaisedAtOnceAndWaitsItsTurn(): void
    {
        $process = self::restoring();
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        self::assertInstanceOf(PaymentChargedBack::class, $notifications[0]);
        self::assertTrue($notifications[0]->disputed->isEqualTo(Money::of('5.00', 'GBP')));
        self::assertSame([], $process->reaction()->commands());

        self::assertSame(PrepaymentChargebackPhase::Restoring, $process->state()->phase);
        self::assertSame(self::DISPUTE, $process->state()->dispute->unwrapOr(null));
        self::assertCount(1, $process->state()->queued);
        self::assertSame('gw-dispute-2', $process->state()->queued[0]->dispute);
        self::assertTrue($process->state()->queued[0]->claim->isEqualTo(Money::of('5.00', 'GBP')));
        self::assertTrue($process->state()->queued[0]->resolution->isNone());
    }

    #[Test]
    public function aClaimOverlappingAnUnresolvedOneIsEscalatedAndNeverTakenOn(): void
    {
        // The Payment lifecycle cannot produce this: a disputed payment is not disputed again
        // until resolved. A resolution names no dispute, so taking the overlap on would let
        // the first claim's win or loss be credited to the second. It is escalated instead.
        $process = self::recovering();
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        $effects = $process->reaction()->effects();
        self::assertCount(1, $effects);
        $escalated = $effects->at(0)->effect;
        self::assertInstanceOf(OverlappingTopUpClaimEscalated::class, $escalated);
        self::assertTrue($escalated->payment->equals(PaymentId::fromString(self::PAYMENT)));
        self::assertSame('gw-dispute-2', $escalated->dispute);
        self::assertTrue($escalated->claim->isEqualTo(Money::of('5.00', 'GBP')));
        self::assertTrue($escalated->disputedAt->isEqualTo(Instant::of(self::DISPUTED_AT)));
        self::assertSame(self::DISPUTE, $escalated->unresolvedDispute);
        self::assertTrue($escalated->detectedBy->equals(EventId::fromString('evt-disputed-2')));

        self::assertSame([], $process->state()->queued);
        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
        self::assertTrue($process->state()->hasHandled(EventId::fromString('evt-disputed-2')));

        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));

        self::assertSame('gw-resolved-1', $process->state()->resolution->unwrapOr(null));
        self::assertSame(self::DISPUTE, $process->state()->dispute->unwrapOr(null));
    }

    #[Test]
    public function aClaimOverlappingAnUnresolvedWaitingOneIsEscalatedNamingThatClaim(): void
    {
        $process = self::restoring();
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $process->handle(self::onPayment(self::dispute('3.00', 'gw-dispute-3'), 'evt-disputed-3'));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        self::assertInstanceOf(OverlappingTopUpClaimEscalated::class, $notifications[0]);
        self::assertSame('gw-dispute-3', $notifications[0]->dispute);
        self::assertSame('gw-dispute-2', $notifications[0]->unresolvedDispute);
        self::assertSame([], $process->reaction()->commands());
        self::assertCount(1, $process->state()->queued);
        self::assertSame('gw-dispute-2', $process->state()->queued[0]->dispute);
    }

    #[Test]
    public function anEscalatedOverlapIsDecidedIdenticallyAndRedeliveredAsNothing(): void
    {
        $saved = self::recovering()->state();
        $first = new PrepaymentChargebackProcess($saved);
        $second = new PrepaymentChargebackProcess($saved);
        $first->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $second->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        self::assertCount(1, $first->reaction()->effects());
        self::assertEquals($first->reaction()->effects()->toArray(), $second->reaction()->effects()->toArray());

        $first->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        self::assertTrue($first->reaction()->isEmpty());
    }

    #[Test]
    public function theSameClaimDeliveredUnderAnotherEnvelopeIsNotRaisedTwice(): void
    {
        $process = self::restoring();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed-copy'));

        self::assertTrue($process->reaction()->isEmpty());

        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-2'),
            'evt-resolved-2',
        ));
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2-copy'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertCount(1, $process->state()->queued);
    }

    #[Test]
    public function aWaitingClaimOpensWhenTheEpisodeAheadOfItCloses(): void
    {
        $process = self::restoring();
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-2'),
            'evt-resolved-2',
        ));

        // The resolution belongs to the waiting claim; the open episode keeps its own.
        self::assertSame('gw-resolved-1', $process->state()->resolution->unwrapOr(null));
        self::assertSame('gw-resolved-2', $process->state()->queued[0]->resolution->unwrapOr(null));
        self::assertSame(DisputeOutcome::Lost, $process->state()->queued[0]->outcome->unwrapOr(null));

        $process->handle(self::onBalance(self::restored(), 'evt-restored'));

        $effects = $process->reaction()->effects();
        self::assertCount(2, $effects);
        $closed = $effects->at(0)->effect;
        self::assertInstanceOf(PaymentDisputeClosed::class, $closed);
        self::assertSame(DisputeOutcome::Won, $closed->outcome);
        $recover = $effects->at(1)->effect;
        self::assertInstanceOf(AddressedCommand::class, $recover);
        self::assertInstanceOf(RecoverChargeback::class, $recover->command);
        self::assertSame('gw-dispute-2', $recover->command->dispute);
        self::assertTrue($recover->command->claim->isEqualTo(Money::of('5.00', 'GBP')));

        $state = $process->state();
        self::assertSame(PrepaymentChargebackPhase::Recovering, $state->phase);
        self::assertSame('gw-dispute-2', $state->dispute->unwrapOr(null));
        self::assertSame('gw-resolved-2', $state->resolution->unwrapOr(null));
        self::assertSame([], $state->queued);

        // Its resolution arrived early, so the episode closes as soon as the recovery lands.
        $process->handle(self::onBalance(
            new BalanceChargebackRecovered(
                PaymentId::fromString(self::PAYMENT),
                'gw-dispute-2',
                Money::of('4.00', 'GBP'),
                Money::of('1.00', 'GBP'),
            ),
            'evt-recovered-2',
        ));

        self::assertSame(DisputeOutcome::Lost, self::closure($process)->outcome);
        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function waitingClaimsOpenOneAtATimeInTheOrderTheyCame(): void
    {
        $process = self::restoring();
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-2'),
            'evt-resolved-2',
        ));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-x'),
            'evt-resolved-x',
        ));
        $process->handle(self::onPayment(self::dispute('3.00', 'gw-dispute-3'), 'evt-disputed-3'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-3'),
            'evt-resolved-3',
        ));

        $queued = $process->state()->queued;
        self::assertCount(2, $queued);
        self::assertSame('gw-resolved-2', $queued[0]->resolution->unwrapOr(null));
        self::assertSame(DisputeOutcome::Won, $queued[0]->outcome->unwrapOr(null));
        self::assertSame('gw-dispute-3', $queued[1]->dispute);
        self::assertSame('gw-resolved-3', $queued[1]->resolution->unwrapOr(null));
        self::assertSame('gw-resolved-1', $process->state()->resolution->unwrapOr(null));

        $process->handle(self::onBalance(self::restored(), 'evt-restored'));

        self::assertSame('gw-dispute-2', $process->state()->dispute->unwrapOr(null));
        self::assertCount(1, $process->state()->queued);
        self::assertSame('gw-dispute-3', $process->state()->queued[0]->dispute);
    }

    #[Test]
    public function handlingTheSameMessageFromTheSameStateDecidesByteIdenticalEffects(): void
    {
        $saved = self::restoring();
        $saved->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        $first = new PrepaymentChargebackProcess($saved->state());
        $second = new PrepaymentChargebackProcess($saved->state());
        $first->handle(self::onBalance(self::restored(), 'evt-restored'));
        $second->handle(self::onBalance(self::restored(), 'evt-restored'));

        self::assertCount(2, $first->reaction()->effects());
        self::assertEquals($first->reaction()->effects()->toArray(), $second->reaction()->effects()->toArray());
    }

    #[Test]
    public function stateSavedBeforeClaimsCouldQueueRebuildsWithNoneWaiting(): void
    {
        $state = new PrepaymentChargebackState(
            PrepaymentChargebackPhase::Watching,
            Some(PaymentId::fromString(self::PAYMENT)),
            None(),
            None(),
            None(),
            None(),
            None(),
        );

        self::assertSame([], $state->queued);
        self::assertSame([], $state->handled);
    }

    // --- Acknowledging the recovery --------------------------------------------

    #[Test]
    public function theBalancesRecoveryIsAcknowledgedAndTheDisputeStaysOpen(): void
    {
        $process = self::recovered_();

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Recovered, $process->state()->phase);
        self::assertTrue($process->state()->hasHandled(EventId::fromString('evt-recovered')));
    }

    #[Test]
    public function aRecoveryOnAnotherBalanceIsNotThisEpisodes(): void
    {
        $process = self::recovering();
        $process->handle(self::onBalance(self::recovered(), 'evt-recovered', balance: 'balance-2'));

        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
    }

    #[Test]
    public function aRecoveryRecordedOnAStreamThatIsNotABalanceIsNotThisEpisodes(): void
    {
        $process = self::recovering();
        $process->handle(self::onPayment(self::recovered(), 'evt-recovered'));

        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
    }

    #[Test]
    public function aRecoveryForAnotherPaymentOrClaimIsNotThisEpisodes(): void
    {
        $process = self::recovering();
        $process->handle(self::onBalance(
            new BalanceChargebackRecovered(
                PaymentId::fromString('payment-2'),
                self::DISPUTE,
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            'evt-other-payment',
        ));
        $process->handle(self::onBalance(
            new BalanceChargebackRecovered(
                PaymentId::fromString(self::PAYMENT),
                'gw-dispute-0',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            'evt-other-claim',
        ));

        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
    }

    #[Test]
    public function aRecoveryWithNoRecoveryCommandedIsIgnored(): void
    {
        $process = self::disputedBeforeTheCredit();
        $process->handle(self::onBalance(self::recovered(), 'evt-recovered'));

        self::assertSame(PrepaymentChargebackPhase::AwaitingBalance, $process->state()->phase);
    }

    // --- Resolution -------------------------------------------------------------

    #[Test]
    public function aLostDisputeClosesOnceTheRecoveryIsAcknowledged(): void
    {
        $process = self::recovered_();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved'));

        $closed = self::closure($process);
        self::assertSame(DisputeOutcome::Lost, $closed->outcome);
        self::assertSame([], $process->reaction()->commands());
        self::assertEpisodeClosed($process);
    }

    #[Test]
    public function aLostDisputeResolvedBeforeTheRecoveryLandedClosesWhenItDoes(): void
    {
        $process = self::recovering();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Recovering, $process->state()->phase);
        self::assertTrue($process->state()->hasHandled(EventId::fromString('evt-resolved')));

        $process->handle(self::onBalance(self::recovered(), 'evt-recovered'));

        self::assertSame(DisputeOutcome::Lost, self::closure($process)->outcome);
        self::assertEpisodeClosed($process);
    }

    #[Test]
    public function aWonDisputeRestoresTheRecoveryAndClosesWhenTheBalanceHasGivenItBack(): void
    {
        $process = self::recovered_();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));

        self::assertSame([], $process->reaction()->notifications());
        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertSame(self::BALANCE, $commands[0]->target->toString());
        $restore = $commands[0]->command;
        self::assertInstanceOf(RestoreChargebackRecovery::class, $restore);
        self::assertSame(self::BALANCE, $restore->customerBalanceId->value);
        self::assertSame(self::PAYMENT, $restore->payment->value);
        self::assertSame(self::DISPUTE, $restore->dispute);
        self::assertSame(PrepaymentChargebackPhase::Restoring, $process->state()->phase);

        $process->handle(self::onBalance(self::restored(), 'evt-restored'));

        $closed = self::closure($process);
        self::assertSame(DisputeOutcome::Won, $closed->outcome);
        self::assertSame('gw-resolved-1', $closed->gatewayEventId);
        self::assertTrue($closed->payment->equals(PaymentId::fromString(self::PAYMENT)));
        self::assertSame([], $closed->orders);
        self::assertEpisodeClosed($process);
    }

    #[Test]
    public function aResolutionWhileTheBalanceIsStillUnknownIsEscalatedAndTheEpisodeKeepsWaiting(): void
    {
        $process = self::disputedBeforeTheCredit();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));

        $effects = $process->reaction()->effects();
        self::assertCount(1, $effects);
        $escalated = $effects->at(0)->effect;
        self::assertInstanceOf(TopUpClaimAwaitingBalanceEscalated::class, $escalated);
        self::assertTrue($escalated->payment->equals(PaymentId::fromString(self::PAYMENT)));
        self::assertSame(self::DISPUTE, $escalated->dispute);
        self::assertSame(DisputeOutcome::Won, $escalated->outcome);
        self::assertSame('gw-resolved-1', $escalated->resolution);
        self::assertTrue($escalated->detectedBy->equals(EventId::fromString('evt-resolved')));

        // It still waits: the credit can arrive late, and then the episode runs to its end.
        self::assertSame(PrepaymentChargebackPhase::AwaitingBalance, $process->state()->phase);
        self::assertSame('gw-resolved-1', $process->state()->resolution->unwrapOr(null));
        self::assertFalse($process->isComplete());

        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited'));
        self::assertRecoveryCommanded($process);
        $process->handle(self::onBalance(self::recovered(), 'evt-recovered'));
        self::assertInstanceOf(RestoreChargebackRecovery::class, $process->reaction()->commands()[0]->command);
    }

    #[Test]
    public function everyResolutionWhileTheBalanceIsUnknownIsEscalatedNamingItsOwnClaim(): void
    {
        $process = self::disputedBeforeTheCredit();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-2'),
            'evt-resolved-2',
        ));

        $notifications = $process->reaction()->notifications();
        self::assertCount(1, $notifications);
        self::assertInstanceOf(TopUpClaimAwaitingBalanceEscalated::class, $notifications[0]);
        self::assertSame('gw-dispute-2', $notifications[0]->dispute);
        self::assertSame(DisputeOutcome::Lost, $notifications[0]->outcome);
        self::assertSame('gw-resolved-2', $notifications[0]->resolution);
        self::assertSame(PrepaymentChargebackPhase::AwaitingBalance, $process->state()->phase);
        self::assertCount(1, $process->state()->queued);
    }

    #[Test]
    public function anEscalatedResolutionIsDecidedIdenticallyAndRedeliveredAsNothing(): void
    {
        $saved = self::disputedBeforeTheCredit()->state();
        $first = new PrepaymentChargebackProcess($saved);
        $second = new PrepaymentChargebackProcess($saved);
        $first->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved'));
        $second->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved'));

        self::assertCount(1, $first->reaction()->effects());
        self::assertEquals($first->reaction()->effects()->toArray(), $second->reaction()->effects()->toArray());

        $first->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved'));

        self::assertTrue($first->reaction()->isEmpty());
    }

    #[Test]
    public function aResolutionWithNoClaimOpenIsIgnored(): void
    {
        $process = self::fundedTopUp();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));

        self::assertTrue($process->state()->resolution->isNone());
        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function aResolutionAddressedToAnotherPaymentIsIgnored(): void
    {
        $process = self::recovered_();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Lost), 'evt-resolved', scope: 'payment-2'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->resolution->isNone());
    }

    #[Test]
    public function aSecondResolutionChangesNothing(): void
    {
        $process = self::recovering();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));
        $process->handle(self::onPayment(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-2'),
            'evt-resolved-again',
        ));

        self::assertSame(DisputeOutcome::Won, $process->state()->outcome->unwrapOr(null));
        self::assertSame('gw-resolved-1', $process->state()->resolution->unwrapOr(null));
    }

    #[Test]
    public function aRestorationThatIsNotThisEpisodesClosesNothing(): void
    {
        $process = self::restoring();
        $process->handle(self::onBalance(self::restored(), 'evt-restored', balance: 'balance-2'));
        $process->handle(self::onBalance(
            new BalanceChargebackRecoveryRestored(
                PaymentId::fromString(self::PAYMENT),
                'gw-dispute-0',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            'evt-other-claim',
        ));

        self::assertSame(PrepaymentChargebackPhase::Restoring, $process->state()->phase);
    }

    #[Test]
    public function aRestorationWithNoRestorationCommandedIsIgnored(): void
    {
        $process = self::recovered_();
        $process->handle(self::onBalance(self::restored(), 'evt-restored'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Recovered, $process->state()->phase);
    }

    // --- Episodes -----------------------------------------------------------------

    #[Test]
    public function aLaterClaimAfterAWonDisputeIsAnEpisodeOfItsOwn(): void
    {
        $process = self::restoring();
        $process->handle(self::onBalance(self::restored(), 'evt-restored'));
        $process->handle(self::onPayment(self::dispute('5.00', 'gw-dispute-2'), 'evt-disputed-2'));

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        $recover = $commands[0]->command;
        self::assertInstanceOf(RecoverChargeback::class, $recover);
        self::assertSame('gw-dispute-2', $recover->dispute);
        self::assertTrue($recover->claim->isEqualTo(Money::of('5.00', 'GBP')));
    }

    #[Test]
    public function aDelayedRedeliveryOfAnEarlierEpisodesClaimOpensNothing(): void
    {
        $process = self::restoring();
        $process->handle(self::onBalance(self::restored(), 'evt-restored'));
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame(PrepaymentChargebackPhase::Watching, $process->state()->phase);
    }

    #[Test]
    public function itNeverCompletes(): void
    {
        $process = self::restoring();
        self::assertFalse($process->isComplete());

        $process->handle(self::onBalance(self::restored(), 'evt-restored'));

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aMessageItDoesNotFollowChangesNothing(): void
    {
        $process = self::recovering();
        $before = $process->state();

        $process->handle(self::onPayment(new stdClass(), 'evt-noise'));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame($before, $process->state());
    }

    #[Test]
    public function rememberingAMessageTwiceKeepsOneRecordOfIt(): void
    {
        $state = PrepaymentChargebackState::fresh()->handled(EventId::fromString('evt-1'));

        self::assertSame($state, $state->handled(EventId::fromString('evt-1')));
        self::assertCount(2, $state->handled(EventId::fromString('evt-2'))->handled);
    }

    // --- Fixtures -------------------------------------------------------------------

    private static function watchedTopUp(): PrepaymentChargebackProcess
    {
        $process = new PrepaymentChargebackProcess();
        $process->handle(self::onPayment(self::initiated(), 'evt-initiated'));

        return $process;
    }

    private static function fundedTopUp(): PrepaymentChargebackProcess
    {
        $process = self::watchedTopUp();
        $process->handle(self::onBalance(self::topUpCredit(), 'evt-credited'));

        return $process;
    }

    private static function disputedBeforeTheCredit(): PrepaymentChargebackProcess
    {
        $process = self::watchedTopUp();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        return $process;
    }

    private static function recovering(): PrepaymentChargebackProcess
    {
        $process = self::fundedTopUp();
        $process->handle(self::onPayment(self::dispute(), 'evt-disputed'));

        return $process;
    }

    private static function recovered_(): PrepaymentChargebackProcess
    {
        $process = self::recovering();
        $process->handle(self::onBalance(self::recovered(), 'evt-recovered'));

        return $process;
    }

    private static function restoring(): PrepaymentChargebackProcess
    {
        $process = self::recovered_();
        $process->handle(self::onPayment(self::resolution(DisputeOutcome::Won), 'evt-resolved'));

        return $process;
    }

    private static function assertRecoveryCommanded(PrepaymentChargebackProcess $process): void
    {
        $commands = $process->reaction()->commands();

        self::assertCount(1, $commands);
        self::assertSame(self::BALANCE, $commands[0]->target->toString());
        self::assertTrue($commands[0]->causation->isNone());

        $recover = $commands[0]->command;
        self::assertInstanceOf(RecoverChargeback::class, $recover);
        self::assertSame(self::BALANCE, $recover->customerBalanceId->value);
        self::assertSame(self::PAYMENT, $recover->payment->value);
        self::assertSame(self::DISPUTE, $recover->dispute);
        self::assertTrue($recover->claim->isEqualTo(Money::of('20.00', 'GBP')));
    }

    private static function assertEpisodeClosed(PrepaymentChargebackProcess $process): void
    {
        $state = $process->state();

        self::assertSame(PrepaymentChargebackPhase::Watching, $state->phase);
        self::assertTrue($state->claim->isNone());
        self::assertTrue($state->dispute->isNone());
        self::assertTrue($state->resolution->isNone());
        self::assertTrue($state->outcome->isNone());
        self::assertTrue($state->payment->isSome());
        self::assertTrue($state->balance->isSome());
        self::assertTrue($state->hasHandled(EventId::fromString('evt-disputed')));
    }

    private static function closure(PrepaymentChargebackProcess $process): PaymentDisputeClosed
    {
        $notifications = $process->reaction()->notifications();

        self::assertCount(1, $notifications);
        self::assertInstanceOf(PaymentDisputeClosed::class, $notifications[0]);

        return $notifications[0];
    }

    private static function onPayment(object $payload, string $eventId, string $scope = self::PAYMENT): ProcessInput
    {
        return self::deliver($payload, $eventId, PaymentId::fromString(self::PAYMENT), $scope);
    }

    private static function onBalance(object $payload, string $eventId, string $balance = self::BALANCE): ProcessInput
    {
        return self::deliver($payload, $eventId, CustomerBalanceId::fromString($balance), self::PAYMENT);
    }

    private static function deliver(
        object $payload,
        string $eventId,
        AggregateRootId $stream,
        string $scope,
    ): ProcessInput {
        return Delivery::of(self::TYPE, $payload, $eventId, $stream, $scope);
    }

    private static function initiated(?string $order = null): PaymentInitiated
    {
        return new PaymentInitiated(
            MethodFamily::AuthCapture,
            Money::of('20.00', 'GBP'),
            Provider::fromString('stripe'),
            $order === null ? None() : Some(OrderId::fromString($order)),
            None(),
        );
    }

    private static function topUpCredit(): BalanceCredited
    {
        return new BalanceCredited(
            Money::of('20.00', 'GBP'),
            CreditOrigin::prepaymentFor(PaymentId::fromString(self::PAYMENT)),
        );
    }

    /**
     * @param non-empty-string $dispute
     */
    private static function dispute(string $amount = '20.00', string $dispute = self::DISPUTE): PaymentDisputed
    {
        return new PaymentDisputed(
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'dispute', 'dp_1'),
            $dispute,
            Instant::of(self::DISPUTED_AT),
        );
    }

    private static function resolution(DisputeOutcome $outcome): PaymentDisputeResolved
    {
        return new PaymentDisputeResolved($outcome, 'gw-resolved-1');
    }

    private static function recovered(): BalanceChargebackRecovered
    {
        return new BalanceChargebackRecovered(
            PaymentId::fromString(self::PAYMENT),
            self::DISPUTE,
            Money::of('4.00', 'GBP'),
            Money::of('16.00', 'GBP'),
        );
    }

    private static function restored(): BalanceChargebackRecoveryRestored
    {
        return new BalanceChargebackRecoveryRestored(
            PaymentId::fromString(self::PAYMENT),
            self::DISPUTE,
            Money::of('4.00', 'GBP'),
            Money::of('16.00', 'GBP'),
        );
    }
}
