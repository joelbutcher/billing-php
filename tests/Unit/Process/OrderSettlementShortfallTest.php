<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ShortfallClaim;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReleaseBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\Notification\ShortfallSettlementUnclaimed;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The settlement saga's side of a balance that settles shortfalls from credit: it records a
 * claim for what the balance could not cover, allocates what later credit pays towards it,
 * and releases what is left once the order no longer needs it.
 */
#[CoversClass(OrderSettlementProcess::class)]
#[CoversClass(OrderSettlementState::class)]
#[CoversClass(ShortfallClaim::class)]
#[CoversClass(AvailableBalance::class)]
#[CoversClass(ShortfallSettlementUnclaimed::class)]
final class OrderSettlementShortfallTest extends TestCase
{
    private const string TYPE = 'order_settlement';

    private const string ORDER = 'order-1';

    private const int PLACED_AT = 1_700_000_000;

    // ------------------------------------------------------- Recording a claim --

    #[Test]
    public function aBalanceThatSettlesShortfallsIsAskedOnceToDrawAndClaimTheWholeRemainder(): void
    {
        // One command, so the balance draws what it holds and claims the rest in a single write,
        // decided from what it holds then. Nothing can land between a separate claim and draw.
        $process = self::placed('4.00', available: '1.50');

        $commands = $process->reaction()->commands();

        self::assertCount(2, $commands);
        self::assertInstanceOf(RecordBalanceShortfall::class, $commands[1]->command);
        self::assertSame('balance-1', $commands[1]->target->toString());
        self::assertTrue($commands[1]->command->customerBalanceId->equals(self::balance()));
        self::assertTrue($commands[1]->command->orderId->equals(self::order()));
        self::assertTrue($commands[1]->command->amount->isEqualTo(self::gbp('4.00')));
        self::assertSame([], self::commandsOf($process, ApplyBalanceToOrder::class));

        $claim = $process->state()->shortfall->expect('a claim was asked for');
        self::assertTrue($claim->balance->equals(self::balance()));
        self::assertTrue($claim->amount->isEqualTo(self::gbp('4.00')));
        self::assertFalse($claim->recorded);
        self::assertTrue($process->state()->offered->isNone(), 'there is no separate draw to wait on');
        self::assertFalse($process->state()->drawOwed);
    }

    #[Test]
    public function aBalanceThatLooksAbleToCoverTheOrderIsStillAskedThroughTheClaim(): void
    {
        // The facts may be stale; the balance decides from what it holds when the claim lands.
        $process = self::placed('4.00', available: '4.00');

        self::assertCount(1, self::commandsOf($process, RecordBalanceShortfall::class));
        self::assertSame([], self::commandsOf($process, ApplyBalanceToOrder::class));
    }

    #[Test]
    public function whatTheBalanceDrawsAtOnceArrivesAsTheClaimsFirstSettlement(): void
    {
        $process = self::placed('10.00', available: '4.00');
        self::recorded($process, amount: '10.00');

        self::settled($process, '4.00');
        self::settled($process, '6.00');

        $claim = $process->state()->shortfall->expect('claimed');
        self::assertTrue($claim->settled->isEqualTo(self::gbp('10.00')));
        self::assertFalse($claim->isOpen());
        self::assertSame([], $process->reaction()->notifications(), 'a claimed remainder asks nobody to pay');
    }

    #[Test]
    public function aBalanceThatDoesNotSettleShortfallsIsDrawnOnAsBefore(): void
    {
        $process = self::placed('4.00', available: '1.50', settles: false);

        $commands = $process->reaction()->commands();

        self::assertCount(2, $commands);
        self::assertInstanceOf(ApplyBalanceToOrder::class, $commands[1]->command);
        self::assertTrue($commands[1]->command->amount->isEqualTo(self::gbp('1.50')));
        self::assertTrue($process->state()->shortfall->isNone());
        self::assertTrue(
            new AvailableBalance(self::order(), self::balance(), self::gbp('1.00'))->settlesShortfalls === false,
        );
    }

    #[Test]
    public function anUnansweredBalanceQuestionClaimsNothingYet(): void
    {
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(self::gbp('4.00'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
            self::ORDER,
        ));

        self::assertSame([], self::commandsOf($process, RecordBalanceShortfall::class));
        self::assertTrue($process->state()->drawOwed);
    }

    #[Test]
    public function creditAppliedByHandBeforeTheClaimIsAskedForStopsTheDraw(): void
    {
        // The placement could not be answered, so the draw is still owed when credit is applied
        // to the order by hand. Claiming the whole remainder then would ask for money the order
        // already has, and the balance would draw what it holds against it at once; so, as with
        // a claim superseded by credit applied by hand, no claim is asked for.
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(self::gbp('10.00'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
            self::ORDER,
        ));

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp('4.00')),
            'evt-by-hand',
            self::balance(),
            self::ORDER,
            ProcessFacts::forBalances(
                FactRequest::availableBalance(self::order()),
                new AvailableBalance(self::order(), self::balance(), self::gbp('6.00'), true),
            ),
        ));

        self::assertSame([], self::commandsOf($process, RecordBalanceShortfall::class));
        self::assertSame([], self::commandsOf($process, ApplyBalanceToOrder::class));
        self::assertFalse($process->state()->drawOwed);
        self::assertTrue($process->state()->shortfall->isNone());
        self::assertSame([], $process->state()->awaiting, 'the application is yours to allocate');
    }

    #[Test]
    public function anApplicationToAnotherOrderBeforeTheClaimLeavesTheDrawOwed(): void
    {
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(self::gbp('10.00'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
            self::ORDER,
        ));

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(OrderId::fromString('order-9'), self::gbp('4.00')),
            'evt-elsewhere',
            self::balance(),
            self::ORDER,
        ));
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp('4.00')),
            'evt-not-a-balance',
            PaymentId::fromString('pay-9'),
            self::ORDER,
        ));

        self::assertTrue($process->state()->drawOwed);
    }

    #[Test]
    public function aClaimIsOnlyAskedForInTheOrdersCurrency(): void
    {
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(self::gbp('4.00'), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
            self::ORDER,
            ProcessFacts::forBalances(
                FactRequest::availableBalance(self::order()),
                new AvailableBalance(self::order(), self::balance(), Money::of('9.00', 'EUR'), true),
            ),
        ));

        self::assertSame([], self::commandsOf($process, RecordBalanceShortfall::class));
        self::assertTrue($process->state()->drawOwed);
    }

    #[Test]
    public function aProcessWaitingForItsClaimToBeRecordedDoesNotComplete(): void
    {
        $process = self::placed('4.00');
        self::cancelled($process);

        self::assertFalse($process->isComplete());
        self::assertSame([], $process->reaction()->commands());
    }

    #[Test]
    public function theRecordedClaimIsTakenOn(): void
    {
        $process = self::placed('4.00');

        self::recorded($process);

        self::assertTrue($process->state()->shortfall->expect('claimed')->recorded);
        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aClaimRecordedOnAnotherBalanceOrForAnotherOrderIsIgnored(): void
    {
        $process = self::placed('4.00');

        self::recorded($process, stream: CustomerBalanceId::fromString('balance-9'));
        self::recorded($process, order: OrderId::fromString('order-9'), eventId: 'evt-recorded-2');
        self::recorded($process, stream: OrderId::fromString(self::ORDER), eventId: 'evt-recorded-3');

        self::assertFalse($process->state()->shortfall->expect('claimed')->recorded);
    }

    #[Test]
    public function aClaimRecordedForAProcessThatAskedForNoneIsIgnored(): void
    {
        $process = self::placed('4.00', settles: false);

        self::recorded($process);

        self::assertTrue($process->state()->shortfall->isNone());
    }

    // ------------------------------------------------------ Settling a claim --

    #[Test]
    public function aSettlementIsAllocatedToTheOrder(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::settled($process, '4.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertTrue($commands[0]->command->source->equals(FundingSourceRef::balanceApplication('balance-1')));
        self::assertTrue($commands[0]->command->offered->isEqualTo(self::gbp('4.00')));
        self::assertTrue($process->state()->shortfall->expect('claimed')->settled->isEqualTo(self::gbp('4.00')));
    }

    #[Test]
    public function aSettlementAsksForTheOutstandingBoundOfItsOrder(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        $request = $process->requires(self::settlementMessage('4.00'))->expect('the settlement is this order\'s money');

        self::assertSame(FactKind::Outstanding, $request->kind);
    }

    #[Test]
    public function aSettlementOnAnotherBalanceIsRaisedRatherThanAllocated(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        $other = CustomerBalanceId::fromString('balance-9');

        self::assertTrue($process->requires(self::settlementMessage('4.00', $other))->isNone());

        self::settled($process, '4.00', stream: $other);

        self::assertSame([], $process->reaction()->commands());
        self::assertTrue($process->state()->shortfall->expect('claimed')->settled->isZero());
        self::assertUnclaimed($process, '4.00', 'balance-9');
    }

    #[Test]
    public function aSettlementForAnotherOrderAsksNothingAndIsIgnored(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        $message = new Message(
            new BalanceAppliedToOrder(OrderId::fromString('order-9'), self::gbp('4.00'), settlesShortfall: true),
            [Header::AGGREGATE_ROOT_ID => self::balance()],
        );

        self::assertTrue($process->requires($message)->isNone());

        self::settled($process, '4.00', order: OrderId::fromString('order-9'));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aSettlementReachingAFreshProcessIsRaisedOnce(): void
    {
        // The settlement carried the credit's correlation, not the order's, so it opened a fresh
        // process. Its money has left the balance, so it is raised, not dropped.
        $process = self::process();

        self::settled($process, '4.00');

        self::assertSame([], $process->reaction()->commands());
        self::assertUnclaimed($process, '4.00', 'balance-1');
        self::assertSame(['evt-settled-4.00'], $process->state()->applications);

        self::settled($process, '2.00');
        self::settled($process, '4.00');

        self::assertTrue($process->reaction()->isEmpty(), 'a redelivery is raised once');
        self::assertSame(['evt-settled-4.00', 'evt-settled-2.00'], $process->state()->applications);
    }

    #[Test]
    public function aSettlementReachingAProcessThatDrewWithoutAClaimIsRaised(): void
    {
        $process = self::placed('4.00', available: '1.50', settles: false);

        self::settled($process, '1.50');

        self::assertSame([], $process->state()->awaiting);
        self::assertTrue($process->state()->offered->isSome(), 'it is never mistaken for the draw');
        self::assertUnclaimed($process, '1.50', 'balance-1');
    }

    #[Test]
    public function aSettlementWithNoScopeIsNotRaised(): void
    {
        $process = self::process();

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp('4.00'), settlesShortfall: true),
            'evt-unscoped',
            self::balance(),
        ));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aRedeliveryOfAnEarlierSettlementIsRecognisedAfterALaterOne(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::settled($process, '1.00');
        self::settled($process, '2.00');

        self::settled($process, '1.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->shortfall->expect('claimed')->settled->isEqualTo(self::gbp('3.00')));
    }

    #[Test]
    public function aSettlementFromAStreamThatIsNotABalanceIsIgnored(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::settled($process, '4.00', stream: OrderId::fromString(self::ORDER));

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function aRedeliveredSettlementIsAllocatedOnce(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::settled($process, '3.00');

        self::settled($process, '3.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->state()->shortfall->expect('claimed')->settled->isEqualTo(self::gbp('3.00')));
    }

    #[Test]
    public function aSettlementIsAllocatedEvenOnceTheOrderIsPaid(): void
    {
        // The credit has already left the balance. Refusing it here would leave that money on
        // no obligation; Allocation spills it as an overpayment instead.
        $process = self::placed('4.00');
        self::recorded($process);
        self::paid($process);

        self::settled($process, '4.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
    }

    /**
     * A claim on an order you closed yourself stays open, so later credit can still settle it.
     * That settlement is not lost: the process is still open for the claim, allocates it, and
     * Allocation spills what the closed order cannot take as an overpayment for you to give back.
     */
    #[Test]
    public function aSettlementAfterYouCloseTheOrderIsStillAllocated(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::cancelled($process);

        self::settled($process, '4.00');

        $commands = $process->reaction()->commands();
        self::assertCount(1, $commands);
        self::assertInstanceOf(AllocateFunding::class, $commands[0]->command);
        self::assertSame([], $process->reaction()->notifications());
    }

    // ------------------------------------------------------- Closing a claim --

    #[Test]
    public function aFullySettledClaimNeedsNoRelease(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::settled($process, '4.00');
        self::allocated($process, '4.00');

        self::paid($process);

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function aClaimStillOpenWhenTheOrderIsPaidIsReleased(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::paid($process);

        $releases = self::commandsOf($process, ReleaseBalanceShortfall::class);
        self::assertCount(1, $releases);
        self::assertInstanceOf(ReleaseBalanceShortfall::class, $releases[0]->command);
        self::assertSame('balance-1', $releases[0]->target->toString());
        self::assertTrue($releases[0]->command->customerBalanceId->equals(self::balance()));
        self::assertTrue($releases[0]->command->orderId->equals(self::order()));
        self::assertSame(ShortfallReleaseReason::PaidElsewhere, $releases[0]->command->reason);
        self::assertTrue($process->state()->shortfall->expect('claimed')->releaseCommanded);
    }

    #[Test]
    public function aCardPaymentWhileTheClaimIsOpenReleasesIt(): void
    {
        // The claim was sized before the card paid part of the order. Left open, the next
        // top-up would pay the whole claim and Allocation would spill the customer's own credit.
        $process = self::placed('30.00');
        self::recorded($process);
        self::initiatedPayment($process);

        self::capturedPayment($process, '10.00');

        $releases = self::commandsOf($process, ReleaseBalanceShortfall::class);
        self::assertCount(1, $releases);
        self::assertInstanceOf(ReleaseBalanceShortfall::class, $releases[0]->command);
        self::assertSame(ShortfallReleaseReason::Superseded, $releases[0]->command->reason);
        self::assertTrue($process->state()->shortfall->expect('claimed')->superseded);
        self::assertFalse($process->state()->isCollectionOver());
    }

    #[Test]
    public function creditAppliedByHandFromTheClaimedBalanceReleasesTheClaim(): void
    {
        // The balance never takes an ordinary application off a claim, so the claim is not
        // what the order still needs once credit has been applied to it by hand. It is
        // released instead, and the process leaves that application for you to allocate.
        $process = self::placed('30.00');
        self::recorded($process, amount: '30.00');

        self::drawAnswered($process, '10.00', 'evt-by-hand');

        self::assertSame([], $process->state()->awaiting);
        self::assertTrue($process->state()->shortfall->expect('claimed')->superseded);
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function creditAppliedByHandBeforeTheClaimIsRecordedReleasesItOnceItIs(): void
    {
        // The application may land on the balance before the claim does. Counting it as part
        // of the claim would close the claim here while the balance still holds it open, so
        // the claim is released whichever lands first.
        $process = self::placed('10.00');
        self::drawAnswered($process, '4.00', 'evt-by-hand');
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));

        self::recorded($process, amount: '10.00');

        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aRedeliveredApplicationByHandDoesNotAskForASecondRelease(): void
    {
        $process = self::placed('30.00');
        self::recorded($process, amount: '30.00');
        self::drawAnswered($process, '10.00', 'evt-by-hand');

        self::drawAnswered($process, '10.00', 'evt-by-hand');

        self::assertTrue($process->reaction()->isEmpty());
    }

    #[Test]
    public function creditAppliedByHandFromAnotherBalanceReleasesTheClaim(): void
    {
        // Money from any balance reaches the order just the same, so the claim no longer
        // measures what it needs. The application is yours to allocate.
        $process = self::placed('30.00');
        self::recorded($process, amount: '30.00');

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp('10.00')),
            'evt-elsewhere',
            CustomerBalanceId::fromString('balance-9'),
            self::ORDER,
            self::obligation(),
        ));

        self::assertSame([], $process->state()->awaiting);
        self::assertTrue($process->state()->shortfall->expect('claimed')->superseded);
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function anApplicationOnAStreamThatIsNotABalanceLeavesTheClaimAlone(): void
    {
        $process = self::placed('30.00');
        self::recorded($process);

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp('10.00')),
            'evt-elsewhere',
            PaymentId::fromString('pay-9'),
            self::ORDER,
            self::obligation(),
        ));

        self::assertFalse($process->state()->shortfall->expect('claimed')->superseded);
    }

    #[Test]
    public function creditAppliedByHandToAnotherOrderLeavesTheClaimAlone(): void
    {
        $process = self::placed('30.00');
        self::recorded($process);

        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(OrderId::fromString('order-9'), self::gbp('10.00')),
            'evt-elsewhere',
            self::balance(),
            self::ORDER,
            self::obligation(),
        ));

        self::assertFalse($process->state()->shortfall->expect('claimed')->superseded);
    }

    #[Test]
    public function aSuspensionKeepsTheClaimSoAResumeLosesNothing(): void
    {
        // A suspension is not money. If finance falls through and you resume, the order still
        // needs the claim, and a balance claims for an order only once.
        $process = self::placed('30.00');
        self::recorded($process);

        self::suspended($process);
        self::fromOrder($process, new OrderSettlementResumed(), 'evt-resumed', 5);

        self::assertFalse($process->state()->shortfall->expect('claimed')->superseded);
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function theLendersAdvanceReleasesTheClaim(): void
    {
        $process = self::placed('30.00');
        self::recorded($process);
        self::suspended($process);

        $process->handle(Delivery::of(
            self::TYPE,
            new LenderAdvanceFunded(
                Provider::fromString('acme_lender'),
                new Vector([self::order()]),
                self::gbp('30.00'),
                new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
                TransactionId::fromString('txn-1'),
                Instant::of(self::PLACED_AT + 86_400),
            ),
            'evt-funded',
            LenderAdvanceId::fromString('advance-1'),
            self::ORDER,
        ));

        self::assertTrue($process->state()->shortfall->expect('claimed')->superseded);
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function otherMoneyBeforeTheClaimIsRecordedReleasesItOnceItIs(): void
    {
        $process = self::placed('30.00');
        self::initiatedPayment($process);
        self::capturedPayment($process, '10.00');
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));

        self::recorded($process);

        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function aWriteOffOnAnotherBalanceIsIgnored(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::cancelled($process);

        self::writtenOff($process, '4.00', CustomerBalanceId::fromString('balance-2'));

        self::assertFalse($process->isComplete());
    }

    /**
     * An order whose remainder is claimed on a balance stays open while the claim does: the
     * claim is the instruction to settle a receivable the ledger still holds.
     */
    #[Test]
    public function aDeadlineFiringWhileTheClaimIsOpenDoesNotExpireTheOrder(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::deadlineFired($process);

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertTrue($process->state()->expiryHeld);
        self::assertTrue($process->state()->deadline->isNone());
        self::assertFalse($process->state()->isCollectionOver());
        self::assertTrue($process->state()->shortfall->expect('claimed')->awaitsRelease());
    }

    #[Test]
    public function aClaimPaidAfterTheDeadlinePaysTheOrder(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::deadlineFired($process);

        self::settled($process, '4.00');
        self::allocated($process, '4.00');
        self::paid($process);
        self::finalised($process);

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertTrue($process->isComplete());
    }

    /** The write-off is the outcome: the order is then asked to expire, and nothing is released. */
    #[Test]
    public function aClaimWrittenOffAfterTheDeadlineExpiresTheOrder(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::deadlineFired($process);

        self::writtenOff($process, '4.00');

        $expiries = self::commandsOf($process, ExpireOrder::class);
        self::assertCount(1, $expiries);
        self::assertSame(self::ORDER, $expiries[0]->target->toString());
        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertTrue($process->state()->isCollectionOver());
        self::assertFalse($process->state()->expiryHeld);

        $process->handle(Delivery::of(
            self::TYPE,
            new OrderExpired(Instant::of(self::PLACED_AT + 90_000)),
            'evt-expired',
            self::order(),
            self::ORDER,
        ));

        self::assertTrue($process->isComplete());
    }

    /**
     * A lender's advance that lands after the deadline supersedes the claim and moves the
     * process to waiting on the advance's allocation; once the claim is released, the order is
     * still asked to expire, as an armed deadline would have done.
     */
    #[Test]
    public function anAdvanceAfterTheDeadlineStillLetsTheOrderExpireOnceTheClaimCloses(): void
    {
        $process = self::placed('30.00');
        self::recorded($process, amount: '30.00');
        self::deadlineFired($process);

        $process->handle(Delivery::of(
            self::TYPE,
            new LenderAdvanceFunded(
                Provider::fromString('acme_lender'),
                new Vector([self::order()]),
                self::gbp('10.00'),
                new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
                TransactionId::fromString('txn-1'),
                Instant::of(self::PLACED_AT + 90_000),
            ),
            'evt-funded',
            LenderAdvanceId::fromString('advance-1'),
            self::ORDER,
        ));
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertSame([], self::commandsOf($process, ExpireOrder::class));

        self::released($process, '30.00', reason: ShortfallReleaseReason::Superseded);

        self::assertCount(1, self::commandsOf($process, ExpireOrder::class));
    }

    #[Test]
    public function anOrderPaidAfterTheDeadlineIsNotAskedToExpireWhenItsClaimIsReleased(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::deadlineFired($process);
        self::paid($process);
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));

        self::released($process, '4.00', reason: ShortfallReleaseReason::PaidElsewhere);

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
    }

    #[Test]
    public function aWriteOffBeforeTheDeadlineExpiresNothing(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::writtenOff($process, '4.00');

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
        self::assertTrue($process->state()->deadline->isSome());
    }

    #[Test]
    public function aSuspendedOrderIsNotAskedToExpireWhenItsClaimIsWrittenOff(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::deadlineFired($process);
        self::suspended($process);

        self::writtenOff($process, '4.00');

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
        self::assertFalse($process->state()->shortfall->expect('claimed')->isOpen());
    }

    #[Test]
    public function otherMoneyAfterTheDeadlineReleasesTheClaimAndExpiresTheOrder(): void
    {
        $process = self::placed('30.00');
        self::recorded($process, amount: '30.00');
        self::initiatedPayment($process);
        self::deadlineFired($process);

        self::capturedPayment($process, '10.00');

        $releases = self::commandsOf($process, ReleaseBalanceShortfall::class);
        self::assertCount(1, $releases);
        self::assertInstanceOf(ReleaseBalanceShortfall::class, $releases[0]->command);
        self::assertSame(ShortfallReleaseReason::Superseded, $releases[0]->command->reason);

        self::released($process, '30.00', reason: ShortfallReleaseReason::Superseded);

        self::assertCount(1, self::commandsOf($process, ExpireOrder::class));
    }

    /**
     * You closed the order yourself while its claim still had something outstanding. The
     * receivable is still owed, so the claim is not released, and the process stays open until
     * you write the claim off.
     */
    #[Test]
    public function aClaimOnAnOrderYouCancelHoldsTheProcessOpenUntilWrittenOff(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);

        self::cancelled($process);

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertFalse($process->isComplete());

        self::writtenOff($process, '4.00');

        self::assertSame([], self::commandsOf($process, ExpireOrder::class));
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aClaimSupersededBeforeItIsRecordedIsHeldOpenOnceYouCancelTheOrder(): void
    {
        $process = self::placed('30.00');
        self::initiatedPayment($process);
        self::capturedPayment($process, '10.00');
        self::cancelled($process);

        self::recorded($process, amount: '30.00');

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertFalse($process->isComplete());
    }

    /**
     * A claim credit has settled in full holds nothing open: the order is being paid, and an
     * expiry commanded while that payment is in flight is refused by an order paid first, as for
     * any other payment.
     */
    #[Test]
    public function aClaimSettledInFullDoesNotHoldTheOrderPastItsDeadline(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::settled($process, '4.00');

        self::deadlineFired($process);

        self::assertCount(1, self::commandsOf($process, ExpireOrder::class));
        self::assertFalse($process->state()->expiryHeld);
    }

    #[Test]
    public function resumingAnOrderHeldPastItsDeadlineArmsAFreshDeadlineInstead(): void
    {
        $state = OrderSettlementState::fresh()->expiryHeldByClaim()->rearmed(DeadlineId::fromString('dl-2'));

        self::assertFalse($state->expiryHeld);
        self::assertTrue($state->deadline->isSome());
    }

    #[Test]
    public function aClaimIsReleasedOnlyOnce(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::paid($process);

        self::cancelled($process);

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    #[Test]
    public function aClaimRecordedAfterTheOrderWasCancelledIsHeldOpen(): void
    {
        $process = self::placed('4.00');
        self::cancelled($process);

        self::recorded($process);

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function theReleaseClosesTheClaimAndLetsTheProcessComplete(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::cancelled($process);

        self::released($process, '4.00', settled: '0.00');

        self::assertFalse($process->state()->shortfall->expect('claimed')->isOpen());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aPartSettledClaimClosesWhenTheRestIsReleased(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::settled($process, '1.00');
        self::allocated($process, '1.00');
        self::cancelled($process);

        self::released($process, '3.00', settled: '1.00');

        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aReleaseWaitsForEverySettlementRecordedBeforeIt(): void
    {
        // The balance settled £4 and then £6 before it released the claim, but the £6 is still
        // on its way here. The release names £10 settled, so the claim stays open until the
        // £6 arrives and is allocated, and only then can the process complete.
        $process = self::placed('10.00');
        self::recorded($process, amount: '10.00');
        self::settled($process, '4.00');
        self::allocated($process, '4.00');
        self::paid($process);
        self::assertCount(1, self::commandsOf($process, ReleaseBalanceShortfall::class));

        self::released($process, '0.00', settled: '10.00', reason: ShortfallReleaseReason::PaidElsewhere);

        self::assertTrue($process->state()->shortfall->expect('claimed')->isOpen());
        self::assertFalse($process->isComplete());

        self::settled($process, '6.00');
        self::allocated($process, '6.00');
        self::finalised($process);

        self::assertFalse($process->state()->shortfall->expect('claimed')->isOpen());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aClaimReleasedByABalanceThatStoppedSettlingRaisesNoFallback(): void
    {
        // The balance was opted out after the saga read it, so it drew £3 and released the claim
        // in the same write. A release the saga did not ask for looks the same as one you made by
        // hand once another payment paid the order, so no fallback is raised for the £1 left:
        // the payment deadline is what acts on it.
        $process = self::placed('4.00', available: '3.00');
        self::recorded($process);
        self::settled($process, '3.00');
        self::allocated($process, '3.00');

        self::released($process, '1.00', settled: '3.00');

        self::assertFalse($process->state()->shortfall->expect('claimed')->isOpen());
        self::assertSame([], $process->reaction()->notifications());
        self::assertSame([], $process->reaction()->commands());
        self::assertFalse($process->isComplete(), 'the order is still collecting');
    }

    #[Test]
    public function aRedeliveredReleaseChangesNothing(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::cancelled($process);
        self::released($process, '4.00', settled: '0.00');

        self::released($process, '4.00', settled: '0.00');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertTrue($process->isComplete());
    }

    #[Test]
    public function aReleaseOnAnotherBalanceOrForAnotherOrderIsIgnored(): void
    {
        $process = self::placed('4.00');
        self::recorded($process);
        self::cancelled($process);

        self::released($process, '4.00', stream: CustomerBalanceId::fromString('balance-9'));
        self::released($process, '4.00', order: OrderId::fromString('order-9'), eventId: 'evt-released-2');

        self::assertFalse($process->state()->shortfall->expect('claimed')->released);
        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aReleaseAlreadySeenIsNotAskedForAgain(): void
    {
        // A release made by hand closed the claim; the order completing asks for nothing more.
        $process = self::placed('4.00');
        self::recorded($process);
        self::released($process, '4.00', settled: '0.00');

        self::finalised($process);

        self::assertSame([], self::commandsOf($process, ReleaseBalanceShortfall::class));
    }

    // --------------------------------------------------------------- Routing --

    #[Test]
    public function claimFactsRouteToTheOrderTheyName(): void
    {
        $recorded = OrderSettlementProcess::route(new Message(
            new BalanceShortfallRecorded(self::order(), self::gbp('4.00'), 1),
        ));
        $released = OrderSettlementProcess::route(new Message(
            new BalanceShortfallReleased(
                self::order(),
                self::gbp('4.00'),
                self::gbp('0.00'),
                ShortfallReleaseReason::OrderFinal,
            ),
        ));
        $writtenOff = OrderSettlementProcess::route(new Message(
            new BalanceShortfallWrittenOff(self::order(), self::gbp('4.00'), self::gbp('0.00'), 'wo-1'),
        ));

        self::assertSame(ProcessRouteKind::Scoped, $recorded->kind);
        self::assertSame([self::ORDER], $recorded->scopes);
        self::assertSame(ProcessRouteKind::Scoped, $released->kind);
        self::assertSame([self::ORDER], $released->scopes);
        self::assertSame(ProcessRouteKind::Scoped, $writtenOff->kind);
        self::assertSame([self::ORDER], $writtenOff->scopes);
    }

    // ----------------------------------------------------------------- State --

    #[Test]
    public function aClaimIsOpenUntilRecordedAndSettledOrReleased(): void
    {
        $claim = ShortfallClaim::asked(self::balance(), self::gbp('4.00'));

        self::assertTrue($claim->isOpen());
        self::assertFalse($claim->awaitsRelease());
        self::assertTrue($claim->settled->isZero());
        self::assertFalse($claim->released);
        self::assertTrue($claim->settledBy(self::gbp('4.00'))->isOpen(), 'not recorded yet');
        self::assertTrue($claim->release(self::gbp('0.00'))->isOpen(), 'not recorded yet');
        self::assertTrue($claim->settledAtRelease->isZero());
        self::assertSame('GBP', $claim->settledAtRelease->getCurrency()->getCurrencyCode());

        $recorded = $claim->recorded();
        self::assertTrue($recorded->awaitsRelease());
        self::assertFalse($recorded->releasing()->awaitsRelease());
        self::assertTrue($recorded->settledBy(self::gbp('3.99'))->isOpen());
        self::assertFalse($recorded->settledBy(self::gbp('4.00'))->isOpen());
        self::assertFalse($recorded->settledBy(self::gbp('4.00'))->awaitsRelease());
        self::assertFalse($recorded->release(self::gbp('0.00'))->isOpen());
        self::assertFalse($recorded->release(self::gbp('0.00'))->awaitsRelease());
        self::assertTrue(
            $recorded->release(self::gbp('1.00'))->isOpen(),
            'a settlement it counted is still on its way',
        );
        self::assertTrue($recorded->settledBy(self::gbp('0.99'))->release(self::gbp('1.00'))->isOpen());
        self::assertFalse($recorded->settledBy(self::gbp('1.00'))->release(self::gbp('1.00'))->isOpen());
        self::assertFalse($recorded->release(self::gbp('1.00'))->settledBy(self::gbp('1.00'))->isOpen());
        self::assertTrue($recorded->release(self::gbp('1.00'))->settledAtRelease->isEqualTo(self::gbp('1.00')));
        self::assertTrue(
            $recorded
                ->release(self::gbp('1.00'))
                ->settledBy(self::gbp('0.50'))
                ->recorded()
                ->releasing()
                ->supersede()
                ->settledAtRelease->isEqualTo(self::gbp('1.00')),
        );
        self::assertTrue($recorded->releasing()->settledBy(self::gbp('1.00'))->releaseCommanded);
        self::assertTrue($recorded->releasing()->release(self::gbp('0.00'))->releaseCommanded);
        self::assertTrue($recorded->releasing()->recorded()->releaseCommanded);
        self::assertTrue($recorded->release(self::gbp('0.00'))->settledBy(self::gbp('1.00'))->released);
        self::assertTrue($recorded->release(self::gbp('0.00'))->recorded()->released);
        self::assertTrue($recorded->release(self::gbp('0.00'))->releasing()->released);
        self::assertTrue($recorded->release(self::gbp('0.00'))->supersede()->released);
        self::assertTrue($recorded->settledBy(self::gbp('1.00'))->releasing()->settled->isEqualTo(self::gbp('1.00')));
        self::assertTrue($recorded->settledBy(self::gbp('1.00'))->recorded()->settled->isEqualTo(self::gbp('1.00')));
        self::assertTrue(
            $recorded->settledBy(self::gbp('1.00'))->release(self::gbp('0.00'))->settled->isEqualTo(self::gbp('1.00')),
        );
        self::assertTrue($claim->settledBy(self::gbp('1.00'))->release(self::gbp('0.00'))->recorded === false);
        self::assertTrue($claim->releasing()->recorded === false);
        self::assertFalse($claim->superseded);
        self::assertTrue($claim->supersede()->superseded);
        self::assertTrue(
            $claim
                ->supersede()
                ->recorded()
                ->releasing()
                ->settledBy(self::gbp('1.00'))
                ->release(self::gbp('0.00'))
                ->superseded,
        );
        self::assertFalse($claim->supersede()->recorded);
        self::assertTrue($claim->supersede()->amount->isEqualTo(self::gbp('4.00')));
        self::assertTrue($claim->supersede()->balance->equals(self::balance()));
    }

    #[Test]
    public function aFreshStateHoldsNoClaim(): void
    {
        self::assertTrue(OrderSettlementState::fresh()->shortfall->isNone());
    }

    // --------------------------------------------------------------- Helpers --

    private static function process(): OrderSettlementProcess
    {
        return new OrderSettlementProcess(Duration::ofDays(7));
    }

    private static function order(): OrderId
    {
        return OrderId::fromString(self::ORDER);
    }

    private static function balance(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString('balance-1');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function placed(
        string $due,
        string $available = '0.00',
        bool $settles = true,
    ): OrderSettlementProcess {
        $process = self::process();
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderPlaced(new OrderTotals(self::gbp($due), []), Instant::of(self::PLACED_AT)),
            'evt-placed',
            self::order(),
            self::ORDER,
            ProcessFacts::forBalances(
                FactRequest::availableBalance(self::order()),
                new AvailableBalance(self::order(), self::balance(), self::gbp($available), $settles),
            ),
        ));

        return $process;
    }

    private static function obligation(): ProcessFacts
    {
        return ProcessFacts::forRequest(
            FactRequest::outstanding(self::order()),
            new ObligationTarget(AllocationId::fromString('alloc-order-1'), self::order(), self::gbp('4.00')),
        );
    }

    private static function recorded(
        OrderSettlementProcess $process,
        ?AggregateRootId $stream = null,
        ?OrderId $order = null,
        string $eventId = 'evt-recorded',
        string $amount = '4.00',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceShortfallRecorded($order ?? self::order(), self::gbp($amount), 1),
            $eventId,
            $stream ?? self::balance(),
            self::ORDER,
        ));
    }

    private static function released(
        OrderSettlementProcess $process,
        string $amount,
        ?CustomerBalanceId $stream = null,
        ?OrderId $order = null,
        string $eventId = 'evt-released',
        string $settled = '0.00',
        ShortfallReleaseReason $reason = ShortfallReleaseReason::OrderFinal,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceShortfallReleased($order ?? self::order(), self::gbp($amount), self::gbp($settled), $reason),
            $eventId,
            $stream ?? self::balance(),
            self::ORDER,
        ));
    }

    private static function writtenOff(
        OrderSettlementProcess $process,
        string $amount,
        ?CustomerBalanceId $stream = null,
        string $settled = '0.00',
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceShortfallWrittenOff(self::order(), self::gbp($amount), self::gbp($settled), 'wo-1'),
            'evt-written-off',
            $stream ?? self::balance(),
            self::ORDER,
        ));
    }

    private static function deadlineFired(OrderSettlementProcess $process): void
    {
        $deadline = $process->state()->deadline->expect('placement arms a deadline');

        $process->handle(Delivery::of(
            self::TYPE,
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + 86_400)),
            'evt-fired',
            self::order(),
            self::ORDER,
        ));
    }

    private static function assertUnclaimed(OrderSettlementProcess $process, string $amount, string $balance): void
    {
        $raised = Vec\filter(
            $process->reaction()->notifications(),
            static fn(object $notification): bool => $notification instanceof ShortfallSettlementUnclaimed,
        );

        self::assertCount(1, $raised);
        self::assertInstanceOf(ShortfallSettlementUnclaimed::class, $raised[0]);
        self::assertTrue($raised[0]->order->equals(self::order()));
        self::assertTrue($raised[0]->balance->equals(CustomerBalanceId::fromString($balance)));
        self::assertTrue($raised[0]->amount->isEqualTo(self::gbp($amount)));
        self::assertTrue($raised[0]->raisedAt->isEqualTo(Instant::of(Delivery::DEFAULT_RECORDED_AT)));
    }

    private static function suspended(OrderSettlementProcess $process): void
    {
        self::fromOrder($process, new OrderSettlementSuspended(), 'evt-suspended', 4);
    }

    private static function fromOrder(
        OrderSettlementProcess $process,
        object $payload,
        string $eventId,
        int $version,
    ): void {
        $process->handle(Delivery::of(self::TYPE, $payload, $eventId, self::order(), self::ORDER, version: $version));
    }

    private static function settlementMessage(string $amount, ?CustomerBalanceId $stream = null): Message
    {
        return new Message(new BalanceAppliedToOrder(self::order(), self::gbp($amount), settlesShortfall: true), [
            Header::AGGREGATE_ROOT_ID => $stream ?? self::balance(),
        ]);
    }

    private static function settled(
        OrderSettlementProcess $process,
        string $amount,
        ?AggregateRootId $stream = null,
        ?OrderId $order = null,
    ): void {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder($order ?? self::order(), self::gbp($amount), settlesShortfall: true),
            'evt-settled-' . $amount,
            $stream ?? self::balance(),
            self::ORDER,
            self::obligation(),
        ));
    }

    private static function initiatedPayment(OrderSettlementProcess $process): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentInitiated(
                MethodFamily::Instant,
                self::gbp('10.00'),
                Provider::fromString('stripe'),
                Some(self::order()),
                None(),
            ),
            'evt-initiated',
            PaymentId::fromString('pay-1'),
            self::ORDER,
        ));
    }

    private static function capturedPayment(OrderSettlementProcess $process, string $amount): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new PaymentCaptured(
                self::gbp($amount),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                'gw-capture-1',
                Instant::of(self::PLACED_AT + 60),
            ),
            'evt-captured',
            PaymentId::fromString('pay-1'),
            self::ORDER,
            self::obligation(),
        ));
    }

    /** An ordinary application from the balance this process drew on, naming its order. */
    private static function drawAnswered(OrderSettlementProcess $process, string $amount, string $eventId): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new BalanceAppliedToOrder(self::order(), self::gbp($amount)),
            $eventId,
            self::balance(),
            self::ORDER,
            self::obligation(),
        ));
    }

    private static function allocated(OrderSettlementProcess $process, string $amount): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new AllocationRecorded(
                FundingSourceRef::balanceApplication('balance-1'),
                self::gbp($amount),
                ObligationRef::forOrder(self::order()),
            ),
            'evt-allocated-' . $amount,
            AllocationId::fromString('alloc-order-1'),
            self::ORDER,
        ));
    }

    private static function paid(OrderSettlementProcess $process): void
    {
        $process->handle(Delivery::of(
            self::TYPE,
            new OrderMarkedPaid(self::gbp('4.00')),
            'evt-paid',
            self::order(),
            self::ORDER,
        ));
    }

    private static function cancelled(OrderSettlementProcess $process): void
    {
        $process->handle(Delivery::of(self::TYPE, new OrderCancelled(), 'evt-cancelled', self::order(), self::ORDER));
    }

    private static function finalised(OrderSettlementProcess $process): void
    {
        $process->handle(Delivery::of(self::TYPE, new OrderCompleted(), 'evt-completed', self::order(), self::ORDER));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<AddressedCommand>
     */
    private static function commandsOf(OrderSettlementProcess $process, string $class): array
    {
        return Vec\filter(
            $process->reaction()->commands(),
            static fn(AddressedCommand $command): bool => $command->command instanceof $class,
        );
    }
}
