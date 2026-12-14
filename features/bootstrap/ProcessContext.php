<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecoverChargeback;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReleaseBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RestoreChargebackRecovery;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\ShortfallWaiverTransactionFactory;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Payments\Command\ExpireAuthorization;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\VoidAuthorization;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Process\AuthCaptureProcess;
use JoelButcher\Billing\Core\Process\ChargebackProcess;
use JoelButcher\Billing\Core\Process\DirectDebitCollectionProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess;
use JoelButcher\Billing\Core\Process\Notification\DirectDebitConfirmationOverdue;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\PaymentDisputeClosed;
use JoelButcher\Billing\Core\Process\Notification\RefundReversalSettled;
use JoelButcher\Billing\Core\Process\Notification\RefundSettled;
use JoelButcher\Billing\Core\Process\Notification\SettlementDiscrepancyEscalated;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Process\SettlementReconciliationProcess;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\InMemory\InMemoryProcessStateStore;
use PHPUnit\Framework\Assert;
use Psl\Collection\Vector;
use Psl\Iter;
use Psl\Str;
use Psl\Str\Byte;
use Psl\Type;
use Psl\Vec;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Acceptance steps for the Process context.
 *
 * These steps run a **miniature integration runner** ({@see self::dispatch()}) over the
 * production sagas: it routes each message per {@see ProcessManager::route()}, loads and
 * compare-and-set-saves state through a real {@see ProcessStateStore}, resolves the
 * read-side facts a handler declared it needs, and applies the resulting keyed effects to
 * the production Order and Allocation aggregates. So the assertions are about the real
 * aggregates' end state — an order reaching `paid`, an allocation's remaining going back
 * up after a clawback — not about a saga's private bookkeeping.
 *
 * State round-trips through the store between every message: the store keeps only what each
 * saga's state() returns and rebuilds the saga from it through {@see self::restore()}. Every
 * scenario is therefore also a rehydration test, and a saga that kept anything outside its state
 * would fail here.
 *
 * Deadlines are captured rather than armed, standing in for the `DeadlineScheduler` port,
 * and can be fired back deliberately so a scenario can prove that a stale one expires
 * nothing.
 *
 * The runner honours the completion contract: a process that reports itself complete is never
 * handed another message. The consumer's own handlers run too, as the ordering guide describes:
 * paid state is recomputed from the allocation total on every `billing.allocation.recorded` and after a
 * chargeback or clawback notification (never on a refund's reversal), and refunded state follows
 * `RefundSettled`. Each delivers the order event it recorded, so the sagas see it.
 */
final class ProcessContext implements Context
{
    private const string CURRENCY = 'GBP';

    private const int PLACED_AT = 1_700_000_000;

    private const int PAYMENT_WINDOW_DAYS = 7;

    private const int AUTHORIZATION_WINDOW_DAYS = 7;

    private const int CONFIRMATION_WINDOW_DAYS = 5;

    private const int EVIDENCE_WINDOW_DAYS = 14;

    private const int REFUND_WINDOW_DAYS = 3;

    private const string CORRELATION = 'checkout-1';

    private const string PAYMENT = 'payment-1';

    private const string REFUND = 'refund-1';

    private const string BALANCE = 'balance-1';

    /**
     * How many relay rounds a funding moment may take before the harness gives up. Three is
     * the longest real chain — place early money, acknowledge it, put the staged draw — plus
     * one to observe that the flow has gone quiet.
     */
    private const int MAX_FUNDING_ROUNDS = 4;

    private const string TENANT = 'acme';

    /** @var array<non-empty-string, Order> */
    private array $orders = [];

    /** @var array<non-empty-string, Allocation> */
    private array $allocations = [];

    /** @var array<non-empty-string, Payment> */
    private array $payments = [];

    /**
     * The customer's credit-on-account, opened only by the scenarios that give them some.
     *
     * Standing in for the read-your-writes projection a consumer's runner must provide: the
     * balance-first fact is answered straight from this aggregate, so the figure the saga
     * pre-caps its offer to is authoritative for the instant it answers for — exactly the
     * freshness the fact channel documents as the adapter's obligation.
     */
    private ?CustomerBalance $balance = null;

    /** @var array<non-empty-string, non-empty-string> allocation id => order id */
    private array $allocationOwners = [];

    /** @var array<non-empty-string, Money> "{order}|{fundingSourceKey}" => net allocated by that source */
    private array $allocatedPerSource = [];

    private InMemoryProcessStateStore $store;

    /** The `shortfall_waiver` the business booked beside the allocation that closed the order's obligation. */
    private ?Transaction $waiver = null;

    /** @var list<ScheduleDeadline> */
    private array $armed = [];

    /** @var list<non-empty-string> */
    private array $cancelled = [];

    /**
     * @var array<non-empty-string, non-empty-string> allocation id => the causation a saga demanded
     *
     * Standing in for the propagation the framework adapter owes: a saga names the causation its
     * command's facts must carry, and the runner is what carries it onto them.
     */
    private array $causations = [];

    /** @var list<ProcessReaction> every reaction the current step produced, across all sagas */
    private array $stepReactions = [];

    private int $eventSequence = 0;

    private int $orderSequence = 0;

    /** @var array{object, int, non-empty-string, Instant}|null the last suspension, to deliver again */
    private ?array $lastSuspension = null;

    /** @var array{object, int, non-empty-string, Instant}|null the last resume, to deliver again */
    private ?array $lastResume = null;

    /** @var list<OrderId> the orders the advance pays for, once the lender has advanced */
    private array $advanceOrders = [];

    /** @var array{list<OrderId>, string}|null the last advance, so it can be delivered again */
    private ?array $lastAdvance = null;

    /**
     * The consumer handlers a delivery triggered, run once that delivery has reached every saga.
     *
     * @var list<Closure(): void>
     */
    private array $consumerWork = [];

    private bool $runningConsumerWork = false;

    /** @var array<non-empty-string, Money> order id => refunded so far, as the consumer's projection keeps it */
    private array $refundedPerOrder = [];

    /** @var list<Money> every overpayment an Allocation stream reported */
    private array $overpayments = [];

    /**
     * While true, `billing.order.marked_paid` is recorded on the order but held back from the sagas, as a
     * slow relay would hold it, until a step delivers it.
     */
    private bool $holdingPaidEvents = false;

    /** @var list<array{OrderMarkedPaid, OrderId}> */
    private array $heldPaidEvents = [];

    /** @var list<object> every command an aggregate refused */
    private array $refusedCommands = [];

    /** @var list<BalanceChargebackRecovered> every recovery the balance recorded and relayed */
    private array $recoveries = [];

    /** While true, the next claim lands to find the credit the saga planned on already spent. */
    private bool $creditSpentBeforeDraw = false;

    public function __construct()
    {
        $this->store = new InMemoryProcessStateStore($this->restore(...));
    }

    // ---------------------------------------------------------------- Given --

    /**
     * Opens the customer's balance with nothing on it, and has it settle what the customer
     * owes from new credit, so an order it cannot cover is claimed against it.
     */
    #[Given("the customer's balance settles shortfalls from new credit")]
    public function theCustomersBalanceSettlesShortfalls(): void
    {
        $this->beginStep();
        $balance = $this->balance ?? CustomerBalance::open(self::balanceId());
        $balance->settleShortfallsFromCredit();
        $balance->releaseEvents();

        $this->balance = $balance;
    }

    #[Given("the customer's credit is spent on something else before the order's claim lands")]
    public function theCreditIsSpentBeforeTheDrawLands(): void
    {
        $this->creditSpentBeforeDraw = true;
    }

    #[When("you write off the order's claim on the balance")]
    public function youWriteOffTheOrdersClaim(): void
    {
        $this->beginStep();
        $balance = $this->balance ?? throw new RuntimeException('The scenario gave the customer no balance.');
        $balance->writeOffShortfall(OrderId::fromString('order-1'), 'wo-1');

        while ($this->confirmBalanceDraw()) {
            $this->confirmAllocations();
        }
    }

    #[Given('the customer has :amount GBP of credit on their account')]
    public function theCustomerHoldsInternalCredit(string $amount): void
    {
        $this->beginStep();
        $balance = CustomerBalance::open(self::balanceId());
        $balance->credit(Money::of($amount, self::CURRENCY), CreditOrigin::of(CreditSource::Goodwill));
        $balance->releaseEvents();

        $this->balance = $balance;
    }

    #[Given('an order for :amount GBP is awaiting payment')]
    #[When('an order for :amount GBP is placed')]
    public function anOrderAwaitingPayment(string $amount): void
    {
        $this->beginStep();
        $this->placeOrder('order-1', $amount);
    }

    #[Given('a second order for :amount GBP is awaiting payment')]
    public function aSecondOrderAwaitingPayment(string $amount): void
    {
        $this->beginStep();
        $this->placeOrder('order-2', $amount);
    }

    #[Given('a deposit of :amount GBP has already been put towards the order')]
    public function aCapturedPaymentIsAllocated(string $amount): void
    {
        $this->beginStep();
        $this->allocations['order-1']->allocate(
            FundingSourceRef::capturedPayment('payment-1'),
            Money::of($amount, self::CURRENCY),
            FundingCapacity::exactly(Money::of($amount, self::CURRENCY)),
        );
    }

    #[Given('the lender advances :amount GBP for the order')]
    public function theLenderAdvancesForThatOrder(string $amount): void
    {
        $this->advance([OrderId::fromString('order-1')], $amount);
    }

    #[Given('the lender advances :amount GBP for both orders')]
    public function theLenderAdvancesForBothOrders(string $amount): void
    {
        $this->advance([OrderId::fromString('order-1'), OrderId::fromString('order-2')], $amount);
    }

    /** You suspend the order's settlement, and the order's own fact reaches the sagas. */
    #[Given("you suspend the order's settlement")]
    public function youSuspendTheOrdersSettlement(): void
    {
        $this->beginStep();
        $this->orders['order-1']->suspendSettlement();
        $this->lastSuspension = $this->orderFact(new OrderSettlementSuspended(), Instant::of(self::PLACED_AT));
        $this->deliverOrderFact($this->lastSuspension);
    }

    /** You resume it, and the order records the resume at that moment. */
    #[Given("you resume the order's settlement :days days later")]
    public function youResumeTheOrdersSettlement(int $days): void
    {
        $this->beginStep();
        $this->orders['order-1']->resumeSettlement();
        $this->lastResume = $this->orderFact(
            new OrderSettlementResumed(),
            Instant::of(self::PLACED_AT + ($days * 86_400)),
        );
        $this->deliverOrderFact($this->lastResume);
    }

    /**
     * The order records your suspension, but the payment deadline fires before the sagas hear of
     * it: the settlement process commands the expiry while the order is already suspended.
     */
    #[When("you suspend the order's settlement just as its payment deadline passes")]
    public function youSuspendAsTheDeadlineFires(): void
    {
        $this->beginStep();
        $this->orders['order-1']->suspendSettlement();
        $this->lastSuspension = $this->orderFact(new OrderSettlementSuspended(), Instant::of(self::PLACED_AT));
        $this->fireDeadline($this->liveDeadline());
        $this->deliverOrderFact($this->lastSuspension);
    }

    /**
     * As above, but the suspension is held back: the sagas hear of it only when a later step
     * delivers it.
     */
    #[When(
        "you suspend the order's settlement just as its payment deadline passes, and news of the suspension is delayed",
    )]
    public function youSuspendAsTheDeadlineFiresHeardLate(): void
    {
        $this->beginStep();
        $this->orders['order-1']->suspendSettlement();
        $this->lastSuspension = $this->orderFact(new OrderSettlementSuspended(), Instant::of(self::PLACED_AT));
        $this->fireDeadline($this->liveDeadline());
    }

    #[When('the suspension arrives again')]
    #[When('the delayed suspension finally arrives')]
    public function theSuspensionIsDeliveredAgain(): void
    {
        $this->beginStep();

        Assert::assertNotNull($this->lastSuspension, 'Nothing has been suspended.');

        $this->deliverOrderFact($this->lastSuspension);
    }

    #[When('the resume arrives again')]
    public function theResumeIsDeliveredAgain(): void
    {
        $this->beginStep();

        Assert::assertNotNull($this->lastResume, 'Nothing has been resumed.');

        $this->deliverOrderFact($this->lastResume);
    }

    #[Given('a settlement report from stripe has been received')]
    public function anIngestedSettlementReport(): void
    {
        $this->beginStep();
        $this->deliver(
            new SettlementReportIngested(
                new SettlementReport(
                    Provider::fromString('stripe'),
                    new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
                    Money::of('97.50', self::CURRENCY),
                    Instant::of(self::PLACED_AT),
                    new SettlementLine(
                        SettlementLineType::Charge,
                        new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_0'),
                        Money::of('100.00', self::CURRENCY),
                        Money::of('2.50', self::CURRENCY),
                    ),
                ),
            ),
            SettlementId::fromString('settlement-1'),
        );
    }

    #[Given('a line in the report was found to match no payment')]
    public function anUnmatchedLineWasDetected(): void
    {
        $this->anUnmatchedLineIsDetected();
    }

    // ----------------------------------------------------------------- When --

    #[When("the advance's allocation is confirmed")]
    public function theAllocationConfirmsTheAdvance(): void
    {
        $this->beginStep();
        $this->confirmAllocations();
    }

    #[When("the advance's allocation is confirmed and the order is marked paid")]
    public function theAllocationConfirmsAndTheOrderIsMarkedPaid(): void
    {
        $this->beginStep();
        $this->confirmAllocations();
        $this->recomputePaidState('order-1');
    }

    #[When('the reversal is confirmed')]
    public function theAllocationConfirmsTheReversal(): void
    {
        $this->beginStep();
        $this->confirmReversals();
    }

    #[When("the lender's funding message arrives again")]
    public function theFundingMessageIsRedelivered(): void
    {
        Assert::assertNotNull($this->lastAdvance, 'No advance has been delivered.');

        $this->advance(...$this->lastAdvance);
    }

    #[When('the clawback message arrives again')]
    public function theClawbackMessageIsRedelivered(): void
    {
        $this->clawBack('900.00');
    }

    #[When('the same unmatched line is reported again')]
    public function theSameDiscrepancyIsRedelivered(): void
    {
        $this->beginStep();
        // The SAME event id: only true redelivery is suppressed, never a distinct event
        // that happens to carry an equal payload.
        $this->deliver(
            new SettlementDiscrepancyDetected($this->unmatchedLine()),
            SettlementId::fromString('settlement-1'),
            'evt-unmatched-1',
        );
    }

    #[When('the lender claws the advance back')]
    public function theLenderClawsTheAdvanceBack(): void
    {
        $this->clawBack('900.00');
    }

    #[When('the lender claws back :amount GBP')]
    public function theLenderClawsBack(string $amount): void
    {
        $this->clawBack($amount);
    }

    #[When('the payment deadline passes')]
    public function thePaymentDeadlineFires(): void
    {
        $this->beginStep();
        $this->fireDeadline($this->liveDeadline());
    }

    #[Given('news that the order is paid is delayed')]
    public function theOrdersPaidEventIsSlowToReachTheSagas(): void
    {
        $this->holdingPaidEvents = true;
    }

    #[When('the news that the order is paid arrives')]
    public function theOrdersPaidEventReachesTheSagas(): void
    {
        $this->beginStep();
        $this->holdingPaidEvents = false;
        $held = $this->heldPaidEvents;
        $this->heldPaidEvents = [];

        Assert::assertNotEmpty($held, 'No paid event is being held back.');

        foreach ($held as [$paid, $order]) {
            $this->deliver($paid, $order);
        }
    }

    #[Then('the order refuses to expire')]
    public function theOrderRefusedTheExpiry(): void
    {
        Assert::assertNotEmpty(Vec\filter(
            $this->refusedCommands,
            static fn(object $command): bool => $command instanceof ExpireOrder,
        ));
    }

    #[When('the cancelled payment deadline goes off anyway')]
    public function theOriginalPaymentDeadlineFiresLate(): void
    {
        // Cancellation races with firing, and cancellation at the port may be best-effort:
        // the deadline the suspension cancelled can still be delivered.
        $this->beginStep();

        Assert::assertNotEmpty($this->cancelled, 'No deadline has been cancelled yet.');

        $this->fireDeadline(DeadlineId::fromString($this->cancelled[0]));
    }

    #[When('a line in the report is found to match no payment')]
    public function anUnmatchedLineIsDetected(): void
    {
        $this->beginStep();
        $this->deliver(
            new SettlementDiscrepancyDetected($this->unmatchedLine()),
            SettlementId::fromString('settlement-1'),
            'evt-unmatched-1',
        );
    }

    #[When('the payout is found not to match the report')]
    public function aPayoutMismatchIsDetected(): void
    {
        $this->beginStep();
        $this->deliver(
            new SettlementDiscrepancyDetected(SettlementDiscrepancy::payoutMismatch(
                Money::of('97.50', self::CURRENCY),
                Money::of('90.00', self::CURRENCY),
            )),
            SettlementId::fromString('settlement-1'),
        );
    }

    // ----------------------------------------------------------------- Then --

    #[Then('the advance is put towards the order as money from the lender')]
    public function theLenderAdvanceIsAllocated(): void
    {
        $allocated = $this->commandsOfType(AllocateFunding::class);

        Assert::assertNotEmpty($allocated, 'The saga allocated nothing.');

        foreach ($allocated as $command) {
            Assert::assertSame(
                'lender_advance',
                $command->source->kind->value,
                'The advance must allocate as a lender advance, exactly like a captured payment does.',
            );
        }
    }

    #[Then('the advance is taken off the order')]
    public function theAdvancesAllocationIsReversed(): void
    {
        Assert::assertNotEmpty(
            $this->commandsOfType(ReverseAllocation::class),
            'A clawback must compensate by reversing the allocation, never by rolling anything back.',
        );
    }

    #[Then('the order has :amount GBP unpaid')]
    public function theOrdersAllocationHasRemaining(string $amount): void
    {
        $this->assertRemaining('order-1', $amount);
    }

    #[Then('the second order has :amount GBP unpaid')]
    public function theSecondOrdersAllocationHasRemaining(string $amount): void
    {
        $this->assertRemaining('order-2', $amount);
    }

    #[Then('the order is marked as :state')]
    public function theFinancedOrderStateIs(string $state): void
    {
        $this->recomputePaidState('order-1');

        Assert::assertSame($state, $this->orders['order-1']->state()->value);
    }

    #[Then('the order has expired')]
    public function theOrderStateIsExpired(): void
    {
        Assert::assertSame('expired', $this->orders['order-1']->state()->value);
    }

    #[Then('the advance is still waiting for its allocation to be confirmed')]
    public function theLenderAdvanceSagaIsStillAwaitingItsAllocation(): void
    {
        // Emitting AllocateFunding is a request, not an outcome: Allocation owns its cap,
        // so the saga may not finish before the stream says what it actually did.
        Assert::assertFalse($this->advanceSaga()->isComplete());
        Assert::assertNotEmpty($this->advanceSaga()->state()->awaiting);
    }

    #[Then('handling of the advance is finished')]
    public function theLenderAdvanceSagaIsComplete(): void
    {
        Assert::assertTrue($this->advanceSaga()->isComplete());
    }

    #[Then('the business has not been told yet')]
    public function noBusinessEventHasBeenRaisedYet(): void
    {
        Assert::assertEmpty(
            $this->notificationsOfType(LenderAdvanceReturned::class),
            'Downstream teardown must wait until the reversal is confirmed.',
        );
    }

    #[Then('the business is told the advance was taken back from the order')]
    public function aBusinessEventIsRaised(): void
    {
        $raised = $this->notificationsOfType(LenderAdvanceReturned::class);

        Assert::assertNotEmpty($raised, 'A return must tell the consumer once its reversals have landed.');
        Assert::assertSame(
            ['order-1'],
            Vec\map($raised[0]->orders, static fn(OrderId $order): string => $order->value),
            'Only orders whose reversal actually confirmed may be named.',
        );
    }

    #[Then('nothing more happens')]
    public function theSagaDecidesNothingFurther(): void
    {
        foreach ($this->stepReactions as $reaction) {
            Assert::assertTrue(
                $reaction->isEmpty(),
                'Dispatch is at-least-once — a redelivered or stale message must decide nothing.',
            );
        }
    }

    #[Then('the order\'s settlement is suspended')]
    public function theOrdersSettlementIsSuspended(): void
    {
        Assert::assertTrue($this->orders['order-1']->isSettlementSuspended());
        Assert::assertTrue($this->settlement()->state()->suspended);
        Assert::assertTrue($this->settlement()->state()->deadline->isNone(), 'A held order has no deadline.');
    }

    #[Then('the payment deadline is cancelled')]
    public function thePendingPaymentDeadlineIsCancelled(): void
    {
        Assert::assertCount(
            1,
            $this->deadlinesOfType(CancelDeadline::class),
            'Nothing may fire against the order once its obligation is settled or handed over.',
        );
    }

    #[Then('the order\'s settlement is resumed')]
    public function theOrdersSettlementIsResumed(): void
    {
        Assert::assertFalse($this->orders['order-1']->isSettlementSuspended());
        Assert::assertFalse($this->settlement()->state()->suspended);
        Assert::assertTrue($this->settlement()->state()->deadline->isSome(), 'A resumed order has a deadline.');
    }

    #[Then('the order\'s settlement is still suspended')]
    public function theOrdersSettlementIsStillSuspended(): void
    {
        Assert::assertTrue(
            $this->orders['order-1']->isSettlementSuspended(),
            'An advance hands the remainder to Allocation; it resumes nothing.',
        );
    }

    #[Then('a new payment deadline is set :days days after the resume')]
    public function aPaymentDeadlineIsScheduledAfterTheResume(int $days): void
    {
        $scheduled = $this->deadlinesOfType(ScheduleDeadline::class);

        Assert::assertCount(1, $scheduled);

        $resumedAt = self::PLACED_AT + (3 * 86_400);

        Assert::assertTrue(
            $scheduled[0]->at->isEqualTo(Instant::of($resumedAt + ($days * 86_400))),
            "The reinstated deadline is at {$scheduled[0]->at}, not {$days} days after the resume.",
        );
    }

    #[Then('the customer is asked for another way to pay')]
    public function aFallbackPaymentMethodIsRequested(): void
    {
        Assert::assertNotEmpty($this->notificationsOfType(FallbackPaymentMethodRequested::class));
    }

    #[Then('the customer is not asked for another way to pay')]
    public function noFallbackPaymentMethodIsRequested(): void
    {
        Assert::assertEmpty(
            $this->notificationsOfType(FallbackPaymentMethodRequested::class),
            'You resumed, so whether the customer needs another way to pay is yours to say.',
        );
    }

    #[Then("the order's settlement is waiting for the allocation")]
    public function theSettlementProcessIsAwaitingItsAllocation(): void
    {
        Assert::assertSame(SettlementPhase::AwaitingAllocation, $this->settlement()->state()->phase);
    }

    #[Then("the order's settlement is still open")]
    public function theSettlementProcessIsNotComplete(): void
    {
        Assert::assertFalse($this->settlement()->isComplete());
    }

    #[Then("the order's settlement is closed")]
    public function theSettlementProcessIsComplete(): void
    {
        Assert::assertTrue($this->settlement()->isComplete());
    }

    #[Then('the problem is passed to someone to investigate')]
    public function theDiscrepancyIsEscalated(): void
    {
        Assert::assertCount(
            1,
            $this->notificationsOfType(SettlementDiscrepancyEscalated::class),
            'A settlement disagreement must reach a human.',
        );
    }

    #[Then('they are shown the whole unmatched line')]
    public function theEscalationCarriesTheWholeLine(): void
    {
        $escalations = $this->notificationsOfType(SettlementDiscrepancyEscalated::class);

        Assert::assertTrue(
            $escalations[0]->discrepancy->equals($this->unmatchedLine()),
            'No report line may be summarised away before an operator sees it.',
        );
    }

    #[Then('nothing is done to fix it automatically')]
    public function noCommandIsIssuedToResolveIt(): void
    {
        foreach ($this->stepReactions as $reaction) {
            Assert::assertSame(
                [],
                $reaction->commands(),
                'A discrepancy is raised, never resolved — the process may not write it away.',
            );
        }
    }

    #[Then(':count problems have been passed on in total')]
    public function discrepanciesHaveBeenEscalatedInTotal(int $count): void
    {
        Assert::assertCount($count, $this->reconciliation()->state()->escalated);
    }

    // --------------------------------------------- Payment collection steps --

    #[Given('a card payment of :amount GBP is authorised for the order')]
    public function aCardAuthorization(string $amount): void
    {
        $this->beginStep();
        $this->initiatePayment(MethodFamily::AuthCapture, $amount, 'stripe');

        $this->payments[self::PAYMENT]->authorize(
            Money::of($amount, self::CURRENCY),
            AuthorizationTerms::survivingPartialCapture(Money::of($amount, self::CURRENCY)),
            $this->authorizationRef(),
        );
        $this->deliver(
            new PaymentAuthorized(
                Money::of($amount, self::CURRENCY),
                AuthorizationTerms::survivingPartialCapture(Money::of($amount, self::CURRENCY)),
                $this->authorizationRef(),
            ),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + 60),
        );
    }

    #[Given('the customer has paid :amount GBP by card')]
    public function aCardPaymentCaptured(string $amount): void
    {
        $this->aCardAuthorization($amount);
        $this->captureAuthorization($amount, 'gw-capture-1');
    }

    /**
     * The consumer's top-up handler: the captured money is credited to the customer's balance
     * as a prepayment naming the payment it came from, and the credit is relayed to the sagas.
     */
    #[Given("the top-up is credited to the customer's balance")]
    public function theTopUpIsCreditedToTheBalance(): void
    {
        $this->beginStep();
        $this->balance ??= CustomerBalance::open(self::balanceId());
        $this->balance->credit(
            $this->payments[self::PAYMENT]->capturedTotal(),
            CreditOrigin::prepaymentFor(PaymentId::fromString(self::PAYMENT), $this->chargeRef()),
        );
        $this->confirmBalanceDraw();
    }

    /**
     * The consumer's top-up handler ran before the payment's own facts reached the sagas:
     * the two streams are ordered only within themselves.
     */
    #[Given("the customer's balance is credited :amount GBP for a top-up the sagas have not seen yet")]
    public function theBalanceIsCreditedBeforeThePaymentIsSeen(string $amount): void
    {
        $this->beginStep();
        $this->balance ??= CustomerBalance::open(self::balanceId());
        $this->balance->credit(
            Money::of($amount, self::CURRENCY),
            CreditOrigin::prepaymentFor(PaymentId::fromString(self::PAYMENT), $this->chargeRef()),
        );
        $this->confirmBalanceDraw();
    }

    #[Then(":recovered GBP of the chargeback is recovered from the customer's balance and :owed GBP is left owed")]
    public function theChargebackIsRecoveredFromTheBalance(string $recovered, string $owed): void
    {
        if (Iter\count($this->recoveries) !== 1) {
            throw new RuntimeException(
                'Expected the chargeback to be recovered once, but it was recovered '
                . Iter\count($this->recoveries)
                . ' times.',
            );
        }

        $recovery = $this->recoveries[0];

        if (!$recovery->recovered->isEqualTo(Money::of($recovered, self::CURRENCY))) {
            throw new RuntimeException("Expected GBP {$recovered} to be recovered, but {$recovery->recovered} was.");
        }

        if (!$recovery->outstanding->isEqualTo(Money::of($owed, self::CURRENCY))) {
            throw new RuntimeException("Expected GBP {$owed} to be left owed, but {$recovery->outstanding} was.");
        }
    }

    #[Given('a direct debit of :amount GBP has been submitted for the order')]
    public function aDirectDebitCollectionSubmitted(string $amount): void
    {
        $this->beginStep();
        $this->initiatePayment(MethodFamily::Mandate, $amount, 'gocardless');

        $this->payments[self::PAYMENT]->submit($this->collectionRef());
        $this->deliver(
            new PaymentSubmitted($this->collectionRef()),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + 60),
        );
    }

    /** Behat matches step text regardless of the Gherkin keyword, so one definition serves both uses. */
    #[Given('the customer asks for a refund of :amount GBP')]
    public function aRefundIsRequested(string $amount): void
    {
        $this->beginStep();
        $this->deliver(
            new RefundRequested(
                RefundedCharge::of(
                    PaymentId::fromString(self::PAYMENT),
                    TransactionId::fromString('txn-charge'),
                    $this->authorizationRef(),
                ),
                Money::of($amount, self::CURRENCY),
                RefundReason::CustomerRequest,
                RefundRoute::toGateway(),
            ),
            RefundId::fromString(self::REFUND),
            recordedAt: Instant::of(self::PLACED_AT + 7_200),
        );
    }

    #[When('the customer makes a one-off card payment of :amount GBP')]
    public function anInstantCardPaymentIsCaptured(string $amount): void
    {
        // No authorization and no mandate: the one-shot family neither AuthCaptureProcess nor
        // DirectDebitCollectionProcess follows, so this is the settlement saga's capture to
        // allocate. Without that, this happy path would leave captured money on no obligation.
        $this->beginStep();
        $payment = $this->nextPaymentId();
        $this->initiatePayment(MethodFamily::Instant, $amount, 'stripe', $payment);
        $this->captureInstantCharge($payment, $amount, 'gw-instant-1');
    }

    #[Given('the customer made a one-off card payment of :amount GBP before the order existed')]
    public function anInstantCapturePrecededTheOrder(string $amount): void
    {
        // Cross-stream dispatch is unordered, so this really happens. No allocations are
        // settled here because there is no order and no obligation yet — the whole point is
        // that the saga has to hold the money until placement gives it somewhere to go.
        $this->beginStep();
        $this->initiatePayment(MethodFamily::Instant, $amount, 'stripe');

        $money = Money::of($amount, self::CURRENCY);
        $occurredAt = Instant::of(self::PLACED_AT + 120);

        $this->payments[self::PAYMENT]->capture($money, $this->chargeRef(), 'gw-instant-1', $occurredAt);
        $this->deliver(
            new PaymentCaptured($money, $this->chargeRef(), 'gw-instant-1', $occurredAt),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: $occurredAt,
        );
    }

    #[When('a one-off card payment of :amount GBP is declined')]
    #[Given('a one-off card payment of :amount GBP was declined')]
    public function anInstantCardPaymentIsDeclined(string $amount): void
    {
        $this->beginStep();
        $this->initiatePayment(MethodFamily::Instant, $amount, 'stripe');
        $this->declinePayment('gw-decline-1');
    }

    #[When('news of the decline arrives again')]
    public function theDeclineWebhookIsRedelivered(): void
    {
        $this->beginStep();
        $this->deliver(
            new PaymentFailed($this->decline(), 'gw-decline-1'),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + 120),
        );
    }

    #[Given('a card payment of :amount GBP is waiting to be authorised')]
    public function aCardAuthorizationWasRequested(string $amount): void
    {
        // Initiated but never authorized: the gateway has yet to answer, which is the
        // only state a decline can arrive in.
        $this->beginStep();
        $this->initiatePayment(MethodFamily::AuthCapture, $amount, 'stripe');
    }

    #[When('the card provider declines the authorisation')]
    public function theGatewayDeclinesTheAuthorization(): void
    {
        $this->beginStep();
        $this->declinePayment('gw-auth-decline-1');
    }

    #[When('news of the one-off card payment arrives again')]
    public function theInstantCaptureWebhookIsRedelivered(): void
    {
        $this->beginStep();
        $this->deliver(
            new PaymentCaptured(
                $this->payments[self::PAYMENT]->capturedTotal(),
                $this->chargeRef(),
                'gw-instant-1',
                Instant::of(self::PLACED_AT + 120),
            ),
            PaymentId::fromString(self::PAYMENT),
            'evt-instant-redelivered',
            Instant::of(self::PLACED_AT + 120),
        );
        $this->settleAllocations();
    }

    #[Then('the order shows as :state')]
    public function theOrderStateIs(string $state): void
    {
        Assert::assertSame($state, $this->orders['order-1']->state()->value);
    }

    #[Then(":amount GBP of the customer's credit is put towards the order")]
    public function internalCreditIsAppliedToTheOrder(string $amount): void
    {
        $applied = Money::of($amount, self::CURRENCY);
        $balance = $this->balance;

        Assert::assertNotNull($balance, 'the scenario gave the customer no credit to draw on');
        Assert::assertTrue(
            $this->allocatedBySource(
                OrderId::fromString('order-1'),
                FundingSourceRef::balanceApplication(self::BALANCE)->key(),
            )->isEqualTo($applied),
            'the balance application must reach the obligation as an ordinary funding source',
        );
    }

    #[Then('the customer has :amount GBP of credit left')]
    public function theCustomerHasInternalCreditLeft(string $amount): void
    {
        $balance = $this->balance;

        Assert::assertNotNull($balance, 'the scenario gave the customer no credit to draw on');
        Assert::assertTrue(
            $balance->internalAvailableIn(Currency::of(self::CURRENCY))->isEqualTo(Money::of($amount, self::CURRENCY)),
        );
    }

    #[Then("none of the customer's credit is used")]
    public function noInternalCreditWasDrawnOn(): void
    {
        Assert::assertSame([], $this->commandsOfType(ApplyBalanceToOrder::class));
    }

    #[Then('the order is paid with :balance GBP of credit and :charge GBP by card')]
    public function theOrderIsFundedByBothSources(string $balance, string $charge): void
    {
        $order = OrderId::fromString('order-1');

        Assert::assertTrue($this->allocatedBySource(
            $order,
            FundingSourceRef::balanceApplication(self::BALANCE)->key(),
        )->isEqualTo(Money::of($balance, self::CURRENCY)));
        Assert::assertTrue($this->allocatedBySource(
            $order,
            FundingSourceRef::capturedPayment(self::PAYMENT)->key(),
        )->isEqualTo(Money::of($charge, self::CURRENCY)));
    }

    #[When('the authorised payment is captured')]
    public function theGatewayCapturesTheAuthorization(): void
    {
        $this->beginStep();
        $this->captureAuthorization(
            $this->payments[self::PAYMENT]->amount()->getAmount()->__toString(),
            'gw-capture-1',
        );
    }

    #[When(':amount GBP of the authorised payment is captured')]
    public function theGatewayCapturesPartOfTheAuthorization(string $amount): void
    {
        $this->beginStep();
        $this->captureAuthorization($amount, 'gw-capture-1');
    }

    #[When('news of the capture arrives again')]
    public function theCaptureWebhookIsRedelivered(): void
    {
        $this->beginStep();
        $this->deliver(
            new PaymentCaptured(
                $this->payments[self::PAYMENT]->capturedTotal(),
                $this->authorizationRef(),
                'gw-capture-1',
                Instant::of(self::PLACED_AT + 120),
            ),
            PaymentId::fromString(self::PAYMENT),
            'evt-capture-redelivered',
            Instant::of(self::PLACED_AT + 120),
        );
    }

    #[When("the authorisation's time limit passes")]
    public function theAuthorizationWindowFires(): void
    {
        $this->fireArmed(
            'authorization-expiry',
            Instant::of(self::PLACED_AT + (self::AUTHORIZATION_WINDOW_DAYS * 86_400)),
        );
    }

    #[When('the order is cancelled')]
    public function theOrderIsCancelled(): void
    {
        $this->beginStep();
        $this->orders['order-1']->cancel();
        $this->deliver(new OrderCancelled(), OrderId::fromString('order-1'));
    }

    #[When('you expire the order yourself')]
    public function youExpireTheOrderYourself(): void
    {
        // The saga never re-arms its deadline once the order has been paid, so a fallen-back
        // order is ended by the consumer, not by the saga's own expiry.
        $this->beginStep();
        $expiredAt = Instant::of(self::PLACED_AT + (30 * 86_400));
        $this->orders['order-1']->expire($expiredAt);
        $this->deliver(new OrderExpired($expiredAt), OrderId::fromString('order-1'));
    }

    #[When('the direct debit is confirmed')]
    public function theSchemeConfirmsTheCollection(): void
    {
        $this->beginStep();
        $this->confirmCollection(Instant::of(self::PLACED_AT + 86_400));
    }

    #[When('the direct debit is confirmed :days days later')]
    public function theSchemeConfirmsTheCollectionDaysLater(int $days): void
    {
        $this->beginStep();
        $this->confirmCollection(Instant::of(self::PLACED_AT + ($days * 86_400)));
    }

    #[When('the time limit for confirming the direct debit passes')]
    public function theConfirmationWindowFires(): void
    {
        $this->fireArmed(
            'confirmation-window',
            Instant::of(self::PLACED_AT + (self::CONFIRMATION_WINDOW_DAYS * 86_400)),
        );
    }

    #[When("the customer's bank charges the payment back")]
    public function theSchemeChargesThePaymentBack(): void
    {
        $this->beginStep();
        $disputedAt = Instant::of(self::PLACED_AT + (10 * 86_400));
        $amount = $this->payments[self::PAYMENT]->capturedTotal();

        $this->payments[self::PAYMENT]->dispute($amount, $this->authorizationRef(), 'gw-dispute-1', $disputedAt);
        $this->deliver(
            new PaymentDisputed($amount, $this->authorizationRef(), 'gw-dispute-1', $disputedAt),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: $disputedAt,
        );
    }

    #[When("the dispute is decided in the merchant's favour")]
    public function theSchemeResolvesTheDispute(): void
    {
        $this->beginStep();
        $this->payments[self::PAYMENT]->resolveDispute(DisputeOutcome::Won, 'gw-resolved-1');
        $this->deliver(
            new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1'),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + (20 * 86_400)),
        );

        // The saga re-allocates what the reversal actually took back; relaying that stream's own
        // fact is what closes the episode.
        $this->confirmAllocations();
    }

    #[When('the dispute is decided against the merchant')]
    public function theSchemeResolvesTheDisputeAgainstTheMerchant(): void
    {
        $this->beginStep();
        $this->payments[self::PAYMENT]->resolveDispute(DisputeOutcome::Lost, 'gw-resolved-1');
        $this->deliver(
            new PaymentDisputeResolved(DisputeOutcome::Lost, 'gw-resolved-1'),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + (20 * 86_400)),
        );
        $this->confirmAllocations();
    }

    #[When('the payer\'s bank raises an indemnity claim')]
    public function thePayersBankRaisesAnIndemnityClaim(): void
    {
        // A direct debit's dispute: the scheme's indemnity claim against the confirmed collection.
        $this->beginStep();
        $claimedAt = Instant::of(self::PLACED_AT + (10 * 86_400));
        $amount = $this->payments[self::PAYMENT]->capturedTotal();

        $this->payments[self::PAYMENT]->dispute($amount, $this->collectionRef(), 'gw-indemnity-1', $claimedAt);
        $this->deliver(
            new PaymentDisputed($amount, $this->collectionRef(), 'gw-indemnity-1', $claimedAt),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: $claimedAt,
        );
    }

    #[When('the order is completed')]
    public function theOrderIsCompleted(): void
    {
        $this->beginStep();
        $this->orders['order-1']->complete();
        $this->deliver(new OrderCompleted(), OrderId::fromString('order-1'));
    }

    #[Then(':amount GBP is recorded as an overpayment')]
    public function anOverpaymentIsDetected(string $amount): void
    {
        Assert::assertCount(1, $this->overpayments, 'exactly one overpayment must have been reported');
        Assert::assertTrue(
            $this->overpayments[0]->isEqualTo(Money::of($amount, self::CURRENCY)),
            "Expected an overpayment of {$amount}, got {$this->overpayments[0]}.",
        );
    }

    #[Then('no new payment deadline is set')]
    public function noPaymentDeadlineIsScheduledAfterTheReversal(): void
    {
        // The placement's deadline is the only one ever armed, and it has been stood down.
        $armed = Vec\filter($this->armed, static fn(ScheduleDeadline $scheduled): bool => Byte\contains(
            $scheduled->id()->value,
            'payment-deadline',
        ));

        Assert::assertCount(1, $armed, 'a reversal must not re-arm the payment deadline');
        Assert::assertContains($armed[0]->id()->value, $this->cancelled);
        Assert::assertTrue($this->settlement()->state()->deadline->isNone());
    }

    #[Then("the order's settlement is still watching for payments")]
    public function theSettlementProcessIsStillFollowingPayments(): void
    {
        Assert::assertSame(SettlementPhase::Paid, $this->settlement()->state()->phase);
        Assert::assertFalse($this->settlement()->isComplete());
    }

    #[Then('the business is told the dispute is closed')]
    public function theDisputeIsReportedClosed(): void
    {
        Assert::assertCount(1, $this->notificationsOfType(PaymentDisputeClosed::class));
    }

    #[When('the payment provider pays the refund out')]
    public function theGatewayPaysTheRefundOut(): void
    {
        $this->beginStep();
        $this->deliver(
            new RefundSucceeded(TransactionId::fromString('txn-refund'), Instant::of(self::PLACED_AT + 10_800)),
            RefundId::fromString(self::REFUND),
            recordedAt: Instant::of(self::PLACED_AT + 10_800),
        );
    }

    #[When('the payment provider reverses the refund')]
    public function theProviderReversesTheRefund(): void
    {
        $this->beginStep();
        $reversedAt = Instant::of(self::PLACED_AT + 86_400);
        $this->deliver(
            new RefundReversed(
                TransactionId::fromString('txn-refund-reversal'),
                new GatewayError(Provider::fromString('stripe'), 'card_closed', 'The card is closed.', false, None()),
                $reversedAt,
            ),
            RefundId::fromString(self::REFUND),
            recordedAt: $reversedAt,
        );
    }

    #[When('the restoration is confirmed')]
    public function theAllocationConfirmsTheRestoration(): void
    {
        $this->beginStep();
        $this->confirmAllocations();
    }

    #[Then('the business is told :amount GBP was put back when the refund was reversed')]
    public function theRefundReversalIsSettledWith(string $amount): void
    {
        $events = $this->notificationsOfType(RefundReversalSettled::class);

        Assert::assertCount(1, $events);
        Assert::assertTrue($events[0]->restored->isEqualTo(Money::of($amount, self::CURRENCY)));
    }

    #[When(':amount GBP of the advance is refunded to the lender')]
    public function partOfTheAdvanceIsRefundedToTheLender(string $amount): void
    {
        $this->beginStep();
        $this->deliver(
            new LenderAdvanceRefundedToLender(
                TransactionId::fromString('txn-refund-to-lender'),
                Money::of($amount, self::CURRENCY),
                [],
                new ExternalRef(Provider::fromString('acme_lender'), 'refund_to_lender', 'rtl_1'),
                new Vector($this->advanceOrders),
                Instant::of(self::PLACED_AT + (200 * 86_400)),
            ),
            self::advanceId(),
            'evt-refund-to-lender',
        );
    }

    #[When('the lender ends the agreement early and takes back :taken GBP, of which :undone GBP undoes the sale')]
    public function theLenderEndsTheAgreementEarly(string $taken, string $undone): void
    {
        $this->endEarly('END-1', 'cancelled', $taken, $undone);
    }

    #[When(
        'the lender ends the agreement early because the customer :reason and takes back :taken GBP, of which :undone GBP undoes the sale',
    )]
    public function theLenderEndsTheAgreementEarlyForAReason(string $reason, string $taken, string $undone): void
    {
        $this->endEarly('DEF-1', $reason, $taken, $undone);
    }

    /**
     * The business decides not to collect what the order still owes. The consumer's handler does
     * two things for one decision, both under the one reference: close the obligation through
     * the allocation, and book the `shortfall_waiver` the ledger will carry.
     */
    #[When('the business waives the :amount GBP shortfall on the order')]
    public function theBusinessWaivesTheShortfall(string $amount): void
    {
        $this->beginStep();

        $money = Money::of($amount, self::CURRENCY);
        $reference = 'WVR-1';

        $this->allocations['order-1']->allocate(
            FundingSourceRef::waiver($reference),
            $money,
            FundingCapacity::exactly($money),
        );
        $this->waiver = ShortfallWaiverTransactionFactory::forWaiver(
            TransactionId::fromString('txn-waiver'),
            OrderId::fromString('order-1'),
            $money,
            $reference,
            Instant::of(self::PLACED_AT + (201 * 86_400)),
        );
    }

    private function endEarly(string $reference, string $reason, string $taken, string $undone): void
    {
        $this->beginStep();
        $this->deliver(
            new LenderAdvanceEndedEarly(
                TransactionId::fromString('txn-end-refund'),
                TransactionId::fromString('txn-end-clawback'),
                Money::of($taken, self::CURRENCY),
                Money::of($undone, self::CURRENCY),
                [],
                new ExternalRef(Provider::fromString('acme_lender'), 'early_ending', $reference),
                EndingReason::fromString($reason),
                new Vector($this->advanceOrders),
                Instant::of(self::PLACED_AT + (200 * 86_400)),
            ),
            self::advanceId(),
            'evt-ended-early',
        );
    }

    // ------------------------------------------- Payment collection asserts --

    #[Then("the authorisation's time limit is cancelled")]
    public function theAuthorizationWindowIsCancelled(): void
    {
        Assert::assertNotEmpty(
            $this->deadlinesOfType(CancelDeadline::class),
            'a fully drawn authorization must not leave its expiry armed',
        );
    }

    #[Then("the authorisation's time limit still stands")]
    public function theAuthorizationWindowIsStillArmed(): void
    {
        Assert::assertSame(
            [],
            $this->deadlinesOfType(CancelDeadline::class),
            'a partial capture leaves the remainder capturable, so its window must stay armed',
        );
    }

    #[Then('the time limit for confirming it is cancelled')]
    public function theConfirmationWindowIsCancelled(): void
    {
        Assert::assertNotEmpty($this->deadlinesOfType(CancelDeadline::class));
    }

    #[Then('the authorisation has expired')]
    public function theAuthorizationHasExpired(): void
    {
        Assert::assertSame('authorization_expired', $this->payments[self::PAYMENT]->state()->value);
    }

    #[Then('the money held on the card is released')]
    public function theMoneyHeldOnTheCardIsReleased(): void
    {
        Assert::assertSame('voided', $this->payments[self::PAYMENT]->state()->value);
    }

    #[Then('someone is told the direct debit is overdue')]
    public function anOverdueConfirmationIsEscalated(): void
    {
        Assert::assertCount(1, $this->notificationsOfType(DirectDebitConfirmationOverdue::class));
    }

    #[Then('nothing is taken off the order')]
    public function noCompensatingCommandIsIssued(): void
    {
        Assert::assertSame(
            [],
            $this->commandsOfType(ReverseAllocation::class),
            'an elapsed window is not an outcome, so nothing may be undone on it',
        );
    }

    #[Then('the business has not been told of the chargeback yet')]
    public function noChargebackBusinessEventYet(): void
    {
        Assert::assertSame([], $this->notificationsOfType(PaymentChargedBack::class));
    }

    #[Then('the business is told of the chargeback')]
    public function aChargebackBusinessEventIsRaised(): void
    {
        $events = $this->notificationsOfType(PaymentChargedBack::class);

        Assert::assertCount(1, $events);
        Assert::assertNotEmpty($events[0]->orders, 'it must name the order whose reversal landed');
    }

    #[Then('the business is told the :amount GBP refund is complete')]
    public function theRefundIsSettledFor(string $amount): void
    {
        $events = $this->notificationsOfType(RefundSettled::class);

        Assert::assertCount(1, $events);
        Assert::assertTrue($events[0]->reversed->isEqualTo(Money::of($amount, self::CURRENCY)));
    }

    #[Then('the business is told :amount GBP went back to the lender')]
    public function aLenderReturnBusinessEventIsRaisedFor(string $amount): void
    {
        $events = $this->notificationsOfType(LenderAdvanceReturned::class);

        Assert::assertCount(1, $events);
        Assert::assertTrue($events[0]->reversed->isEqualTo(Money::of($amount, self::CURRENCY)));
    }

    #[Then('the business is told :undone GBP of the order was refunded and :owedAgain GBP is owed again')]
    public function aBusinessEventSaysWhatWasRefundedAndWhatIsOwedAgain(string $undone, string $owedAgain): void
    {
        $events = $this->notificationsOfType(LenderAdvanceEndingReturned::class);

        Assert::assertCount(1, $events);
        Assert::assertSame([], $this->notificationsOfType(LenderAdvanceReturned::class));
        Assert::assertNotEmpty($events[0]->orders, 'it must name the order whose reversal landed');
        Assert::assertTrue($events[0]->undone->isEqualTo(Money::of($undone, self::CURRENCY)));
        Assert::assertTrue($events[0]->owedAgain->isEqualTo(Money::of($owedAgain, self::CURRENCY)));
    }

    #[Then('the waiver is booked as a :type transaction of :amount GBP')]
    public function theWaiverIsBookedAs(string $type, string $amount): void
    {
        $waiver = $this->waiver ?? throw new RuntimeException('No waiver was booked.');

        Assert::assertSame($type, $waiver->type->wireName());
        Assert::assertSame(
            (string) Money::of($amount, self::CURRENCY),
            (string) $waiver->money,
            "Booked {$waiver->money}.",
        );
    }

    #[Then('the waiver is booked as :posting')]
    public function theWaiverIsBookedAsPosting(string $posting): void
    {
        $waiver = $this->waiver ?? throw new RuntimeException('No waiver was booked.');
        $entry = new DefaultPostingPolicy(new SingleBank('main'))->post($waiver, new DefaultChartOfAccounts());
        $debits = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isDebit()),
            static fn($line): string => "Dr {$line->account->code}",
        );
        $credits = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isCredit()),
            static fn($line): string => "Cr {$line->account->code}",
        );

        Assert::assertSame($posting, Str\join([...$debits, ...$credits], ' / '));
    }

    #[Then(
        'the business is told the customer :reason, :undone GBP of the order was refunded and :owedAgain GBP is owed again',
    )]
    public function aBusinessEventSaysWhyTheEndingHappenedAndWhatIsOwedAgain(
        string $reason,
        string $undone,
        string $owedAgain,
    ): void {
        $this->aBusinessEventSaysWhatWasRefundedAndWhatIsOwedAgain($undone, $owedAgain);

        $events = $this->notificationsOfType(LenderAdvanceEndingReturned::class);

        Assert::assertSame($reason, $events[0]->reason->value);
    }

    // -------------------------------------------------------------- Runner --

    /**
     * Route one message to every process instance it addresses, advance each under
     * compare-and-set, and apply what they decided. This is the job a consumer's integration
     * runner does; doing it here is what makes the assertions above about real aggregates.
     */
    private function deliver(
        object $payload,
        AggregateRootId $stream,
        ?string $eventId = null,
        ?Instant $recordedAt = null,
        ?string $causation = null,
        ?int $version = null,
    ): void {
        if ($this->holdingPaidEvents && $payload instanceof OrderMarkedPaid && $stream instanceof OrderId) {
            $this->heldPaidEvents[] = [$payload, $stream];

            return;
        }

        $this->eventSequence++;
        $recorded = Instants::toNative($recordedAt ?? Instant::of(self::PLACED_AT));
        $message = new Message($payload, [
            MessageHeaders::TENANT_ID => self::TENANT,
            MessageHeaders::CORRELATION_ID => self::CORRELATION,
            Header::EVENT_ID => $eventId ?? "evt-{$this->eventSequence}",
            Header::AGGREGATE_ROOT_ID => $stream,
            // Mandatory in production (EventSauce's DefaultHeadersDecorator stamps it), and the
            // only anchor available to the payment flows: `billing.payment.authorized`,
            // `billing.payment.submitted` and `billing.payment.voided` carry no instant of their own.
            Header::TIME_OF_RECORDING => $recorded->format(Message::TIME_OF_RECORDING_FORMAT),
            Header::TIME_OF_RECORDING_FORMAT => Message::TIME_OF_RECORDING_FORMAT,
        ]);

        if ($causation !== null) {
            $message = $message->withHeader(MessageHeaders::CAUSATION_ID, $causation);
        }

        // The repository stamps every recorded message with its position on the stream.
        if ($version !== null) {
            $message = $message->withHeader(Header::AGGREGATE_ROOT_VERSION, $version);
        }

        foreach ($this->processTypes() as $type => $factory) {
            $this->dispatch($type, $factory, $message);
        }

        if ($payload instanceof AllocationRecorded && $stream instanceof AllocationId) {
            $owner = $this->allocationOwners[$stream->value] ?? null;

            if ($owner !== null) {
                $this->consumerWork[] = fn() => $this->recomputePaidState($owner);
            }
        }

        if ($payload instanceof AllocationOverpaymentDetected) {
            $this->overpayments[] = $payload->excess;
        }

        $this->runConsumerWork();
    }

    /**
     * Run the consumer handlers queued so far. Each may record an order event and deliver it,
     * which can queue more; the queue is drained in order, one handler at a time.
     */
    private function runConsumerWork(): void
    {
        if ($this->runningConsumerWork) {
            return;
        }

        $this->runningConsumerWork = true;

        try {
            while ($this->consumerWork !== []) {
                $work = array_shift($this->consumerWork);
                $work();
            }
        } finally {
            $this->runningConsumerWork = false;
        }
    }

    /**
     * The consumer's paid-state handler, exactly as the ordering guide writes it, applied only from
     * states that accept the move: zero allocated is unpaid, less than due is partially paid, and
     * the full amount is paid.
     */
    private function recomputePaidState(string $order, bool $fundingTakenBack = false): void
    {
        $allocation = $this->allocations[$order];
        $aggregate = $this->orders[$order];
        $allocated = $allocation->totalAllocated();
        $state = $aggregate->state();
        $id = OrderId::fromString($order);
        // A partially refunded order falls back only when a chargeback or a clawback takes what it
        // still holds; new funding arriving leaves its refund state alone.
        $reversible = $fundingTakenBack ? [OrderState::PartiallyRefunded] : [];

        if ($allocated->isZero()) {
            if (Iter\contains([OrderState::Paid, OrderState::PartiallyPaid, ...$reversible], $state)) {
                $aggregate->markUnpaid();
                $this->deliver(new OrderMarkedUnpaid(), $id);
            }

            return;
        }

        if ($allocated->isLessThan($allocation->obligationTotal())) {
            if (Iter\contains([
                OrderState::Placed,
                OrderState::PartiallyPaid,
                OrderState::Paid,
                OrderState::Refunded,
                ...$reversible,
            ], $state)) {
                $aggregate->markPartiallyPaid($allocated);
                $this->deliver(new OrderMarkedPartiallyPaid($allocated), $id);
            }

            return;
        }

        if (Iter\contains([
            OrderState::Placed,
            OrderState::PartiallyPaid,
            OrderState::Refunded,
            OrderState::PartiallyRefunded,
        ], $state)) {
            $aggregate->markPaid($allocated);
            $this->deliver(new OrderMarkedPaid($allocated), $id);
        }
    }

    /**
     * Money given back on an order. On a partially paid or unpaid order it is a funding reversal,
     * so paid state is recomputed; on a paid or completed order it is a refund.
     */
    private function giveBack(OrderId $order, Money $amount): void
    {
        if (Iter\contains([OrderState::Placed, OrderState::PartiallyPaid], $this->orders[$order->value]->state())) {
            $this->recomputePaidState($order->value);

            return;
        }

        $this->recordRefund($order, $amount);
    }

    /**
     * What a refund to the lender gave back on one order. The notification names the orders, not
     * a figure per order, so it is what the order no longer holds, less what it already counted.
     */
    private function refundedToLender(OrderId $order): Money
    {
        $funded = $this->orders[$order->value]->funded()->expect('an order the advance funded was marked funded');

        return $funded
            ->minus($this->allocations[$order->value]->totalAllocated())
            ->minus($this->refundedPerOrder[$order->value] ?? Money::zero(self::CURRENCY));
    }

    /**
     * The consumer's refunded-state handler: a running refunded total per order, counting each refund
     * once, marked refunded once it reaches what the order was funded and partially refunded with the
     * running total before that. A total that has not grown is skipped, since the order refuses it.
     */
    private function recordRefund(OrderId $order, Money $refunded): void
    {
        $aggregate = $this->orders[$order->value];
        $total = ($this->refundedPerOrder[$order->value] ?? Money::zero(self::CURRENCY))->plus($refunded);
        $this->refundedPerOrder[$order->value] = $total;
        $funded = $aggregate->funded()->expect('a refunded order was marked funded');

        if (!$total->isGreaterThan($aggregate->refunded()->unwrapOr(Money::zero(self::CURRENCY)))) {
            return;
        }

        if ($total->isEqualTo($funded)) {
            $aggregate->markRefunded($total);
            $this->deliver(new OrderMarkedRefunded($total), $order);

            return;
        }

        if (Iter\contains(
            [OrderState::Paid, OrderState::Completed, OrderState::PartiallyRefunded],
            $aggregate->state(),
        )) {
            $aggregate->markPartiallyRefunded($total);
            $this->deliver(new OrderMarkedPartiallyRefunded($total), $order);
        }
    }

    /**
     * Every saga, built fresh from null or rebuilt around the state the store saved. A saved state
     * of the wrong class fails the assertion rather than quietly starting the saga over.
     *
     * @return array<class-string<ProcessManager>, Closure(?object): ProcessManager>
     */
    private function processTypes(): array
    {
        $window = Duration::ofDays(self::PAYMENT_WINDOW_DAYS);

        return [
            OrderSettlementProcess::class => static fn(?object $s): ProcessManager => new OrderSettlementProcess(
                $window,
                Type\nullable(Type\instance_of(OrderSettlementState::class))->assert($s),
            ),
            LenderAdvanceProcess::class => static fn(?object $s): ProcessManager => new LenderAdvanceProcess(
                Type\nullable(Type\instance_of(LenderAdvanceState::class))->assert($s),
            ),
            LenderAdvanceReturnProcess::class =>
                static fn(?object $s): ProcessManager => new LenderAdvanceReturnProcess(
                    Type\nullable(Type\instance_of(LenderAdvanceReturnState::class))->assert($s),
                ),
            SettlementReconciliationProcess::class =>
                static fn(?object $s): ProcessManager => new SettlementReconciliationProcess(
                    Type\nullable(Type\instance_of(SettlementReconciliationState::class))->assert($s),
                ),
            // Registering every saga against every message is the point: a flow that reacted to
            // something it does not own would show up as an unexpected command here.
            AuthCaptureProcess::class => static fn(?object $s): ProcessManager => new AuthCaptureProcess(
                Duration::ofDays(self::AUTHORIZATION_WINDOW_DAYS),
                Type\nullable(Type\instance_of(PaymentCollectionState::class))->assert($s),
            ),
            DirectDebitCollectionProcess::class =>
                static fn(?object $s): ProcessManager => new DirectDebitCollectionProcess(
                    Duration::ofDays(self::CONFIRMATION_WINDOW_DAYS),
                    Type\nullable(Type\instance_of(PaymentCollectionState::class))->assert($s),
                ),
            ChargebackProcess::class => static fn(?object $s): ProcessManager => new ChargebackProcess(
                Duration::ofDays(self::EVIDENCE_WINDOW_DAYS),
                Type\nullable(Type\instance_of(PaymentCompensationState::class))->assert($s),
            ),
            RefundProcess::class => static fn(?object $s): ProcessManager => new RefundProcess(
                Duration::ofDays(self::REFUND_WINDOW_DAYS),
                Type\nullable(Type\instance_of(RefundCoordinationState::class))->assert($s),
            ),
            PrepaymentChargebackProcess::class =>
                static fn(?object $s): ProcessManager => new PrepaymentChargebackProcess(
                    Type\nullable(Type\instance_of(PrepaymentChargebackState::class))->assert($s),
                ),
        ];
    }

    /**
     * The store's restore closure: rebuild the saga registered under $type around its saved state.
     */
    private function restore(ProcessType $type, object $state): ProcessManager
    {
        foreach ($this->processTypes() as $class => $build) {
            if ($class::type()->equals($type)) {
                return $build($state);
            }
        }

        throw new LogicException("No saga is registered for process type \"{$type->value}\".");
    }

    /**
     * @param class-string<ProcessManager> $type
     * @param Closure(?object): ProcessManager $factory
     */
    private function dispatch(string $type, Closure $factory, Message $message): void
    {
        $route = $type::route($message);

        foreach ($this->keysFor($type, $route) as $key) {
            $stored = $this->store->load($key)->unwrapOr(null);

            // The runner contract: a complete process can be revived by no further message.
            if ($stored !== null && $stored->process->isComplete()) {
                continue;
            }

            $process = $stored === null ? $factory(null) : $stored->process;
            $version = $stored === null ? ProcessStateStore::NEW_PROCESS : $stored->version;

            $facts = $this->resolve($process->requires($message));
            $process->handle(new ProcessInput($key, $message, $facts));

            $reaction = $process->reaction();
            $saved = $this->store->save($key, $process, $version, $reaction);

            Assert::assertTrue($saved->isOk(), 'the scenario is single-threaded, so no save may conflict');

            $this->stepReactions[] = $reaction;
            $this->apply($reaction);
        }
    }

    /**
     * @param class-string<ProcessManager> $type
     *
     * @return list<ProcessStateKey>
     */
    private function keysFor(string $type, ProcessRoute $route): array
    {
        $base = new ProcessStateKey(
            $type::type(),
            TenantId::fromString(self::TENANT),
            CorrelationId::fromString(self::CORRELATION),
        );

        return match ($route->kind) {
            ProcessRouteKind::None => [],
            ProcessRouteKind::Unscoped => [$base],
            ProcessRouteKind::Scoped => Vec\map(
                $route->scopes,
                static fn(string $scope): ProcessStateKey => $base->withScope($scope),
            ),
            // Every instance the store already knows about under this correlation, plus the
            // aggregates a first message could still start one for. The store half is
            // load-bearing rather than belt-and-braces: a settlement process that learned of
            // its funding payment before its own `billing.order.placed` is live and holding money,
            // and a candidate list drawn only from placed orders would leave a broadcast
            // capture unable to reach it.
            ProcessRouteKind::Workflow => Vec\map(
                Vec\unique([
                    ...$this->store->scopesIn($base),
                    ...Vec\keys($this->orders),
                    ...Vec\keys($this->payments),
                ]),
                static fn(string $scope): ProcessStateKey => $base->withScope($scope),
            ),
        };
    }

    /**
     * The read-side port, answered from the production Allocation aggregates — and answered
     * to the QUESTION that was asked. The request names the bound, so no guessing is
     * involved: an outstanding balance and a per-source allocation are different numbers,
     * and on an order funded by a deposit plus an advance, guessing gets one of them wrong.
     */
    private function resolve(Option $requested): ProcessFacts
    {
        $request = $requested->unwrapOr(null);

        if ($request === null) {
            return ProcessFacts::none();
        }

        if ($request->kind === FactKind::AvailableBalance) {
            return $this->resolveAvailableBalance($request);
        }

        /** @var list<ObligationTarget> $targets */
        $targets = [];

        foreach ($request->orders as $order) {
            $allocation = $this->allocations[$order->value] ?? null;

            if ($allocation === null) {
                continue;
            }

            $bound = match ($request->kind) {
                FactKind::Outstanding => $allocation->remaining(),
                FactKind::AllocatedBySource => $this->allocatedBySource(
                    $order,
                    $request->fundingSource->unwrapOr(null),
                ),
            };

            $targets[] = new ObligationTarget(AllocationId::fromString("alloc-{$order->value}"), $order, $bound);
        }

        return ProcessFacts::forRequest($request, ...$targets);
    }

    private function resolveAvailableBalance(FactRequest $request): ProcessFacts
    {
        $balance = $this->balance;

        // A customer holding nothing is answered as an explicit ZERO, not as silence. The
        // distinction is load-bearing: the saga treats an unanswered question as a reason to
        // ask again rather than as evidence there is no credit, so a projection that stayed
        // quiet about a customer with no balance would hold every order open for ever.
        $available = $balance === null
            ? Money::zero(self::CURRENCY)
            : $balance->internalAvailableIn(Currency::of(self::CURRENCY));

        return ProcessFacts::forBalances($request, ...Vec\map(
            $request->orders,
            static fn(OrderId $order): AvailableBalance => new AvailableBalance(
                $order,
                self::balanceId(),
                $available,
                $balance?->settlesShortfallsFromCredit() ?? false,
            ),
        ));
    }

    /**
     * What ONE funding source allocated to an order, tracked from the commands actually
     * applied — the figure a compensation is bounded by. The order's total net would include
     * a deposit the customer paid, which a lender may not reclaim.
     */
    private function allocatedBySource(OrderId $order, ?string $fundingSource): Money
    {
        return $this->allocatedPerSource["{$order->value}|{$fundingSource}"] ?? Money::zero(self::CURRENCY);
    }

    private function apply(ProcessReaction $reaction): void
    {
        foreach ($reaction->effects() as $effect) {
            $this->applyEffect($effect->effect);
        }

        foreach ($reaction->notifications() as $notification) {
            $this->queueConsumerHandler($notification);
        }
    }

    /**
     * The notifications a consumer acts on. A chargeback or a clawback has taken money back, so
     * paid state is recomputed; a settled refund or a refund to the lender gives money back. A
     * refund's reversal alone triggers nothing.
     */
    private function queueConsumerHandler(object $notification): void
    {
        if (
            $notification instanceof LenderAdvanceReturned
            && $notification->kind === AdvanceReturnKind::RefundToLender
        ) {
            foreach ($notification->orders as $order) {
                $this->consumerWork[] = fn() => $this->giveBack($order, $this->refundedToLender($order));
            }

            return;
        }

        if ($notification instanceof PaymentChargedBack || $notification instanceof LenderAdvanceReturned) {
            foreach ($notification->orders as $order) {
                $this->consumerWork[] = fn() => $this->recomputePaidState($order->value, fundingTakenBack: true);
            }

            return;
        }

        if ($notification instanceof RefundSettled) {
            $this->consumerWork[] = fn() => $this->giveBack($notification->order, $notification->reversed);

            return;
        }

        // A reversed refund is no longer a refund: it leaves the refunded total, and the order
        // follows its restored allocation.
        if ($notification instanceof RefundReversalSettled) {
            $this->consumerWork[] = function () use ($notification): void {
                $order = $notification->order->value;
                $this->refundedPerOrder[$order] = ($this->refundedPerOrder[$order] ?? Money::zero(
                    self::CURRENCY,
                ))->minus($notification->refunded);
                $this->recomputePaidState($order);
            };
        }
    }

    private function applyEffect(object $effect): void
    {
        if ($effect instanceof AddressedCommand) {
            $this->applyCommand($effect);

            return;
        }

        if ($effect instanceof ScheduleDeadline) {
            $this->armed[] = $effect;

            return;
        }

        if ($effect instanceof CancelDeadline) {
            $this->cancelled[] = $effect->id()->value;
        }
    }

    private function applyCommand(AddressedCommand $addressed): void
    {
        $target = $addressed->target->toString();
        $command = $addressed->command;

        $addressed->causation->inspect(function (string $causation) use ($target): void {
            $this->causations[$target] = $causation;
        });

        if ($command instanceof AllocateFunding) {
            $allocation = $this->allocationFor($target);
            $before = $allocation->totalAllocated();
            $allocation->allocate($command->source, $command->offered, $command->capacity);
            $this->trackPerSource($target, $command->source, $allocation->totalAllocated()->minus($before));

            return;
        }

        if ($command instanceof CloseAllocation) {
            $this->allocationFor($target)->close();

            return;
        }

        if ($command instanceof ReverseAllocation) {
            $allocation = $this->allocationFor($target);
            $allocation->reverse($command->source, $command->obligation, $command->amount);
            $this->trackPerSource($target, $command->source, $command->amount->negated());

            return;
        }

        if ($command instanceof ApplyBalanceToOrder) {
            $balance = $this->balance;

            Assert::assertNotNull($balance, 'a draw was commanded against a balance no scenario opened');
            Assert::assertSame(self::BALANCE, $target, 'the draw is addressed to the stream the facts named');

            $balance->applyToOrder($command->orderId, $command->amount);

            return;
        }

        if ($command instanceof RecordBalanceShortfall || $command instanceof ReleaseBalanceShortfall) {
            $balance = $this->balance;

            Assert::assertNotNull($balance, 'a claim was commanded against a balance no scenario opened');
            Assert::assertSame(self::BALANCE, $target, 'the claim is addressed to the stream the facts named');

            // Something else spent the credit between the read the saga planned on and its claim
            // landing, so the balance draws from what it holds then: nothing.
            if ($command instanceof RecordBalanceShortfall && $this->creditSpentBeforeDraw) {
                $balance->debit($balance->internalAvailableIn(Currency::of(self::CURRENCY)));
                $balance->releaseEvents();
                $this->creditSpentBeforeDraw = false;
            }

            if ($command instanceof RecordBalanceShortfall) {
                $balance->recordShortfall($command->orderId, $command->amount);
            } else {
                $balance->releaseShortfall($command->orderId, $command->reason);
            }

            // The balance's own fact is what acknowledges the claim, so relay it.
            $this->consumerWork[] = fn() => $this->confirmBalanceDraw();

            return;
        }

        if ($command instanceof RecoverChargeback || $command instanceof RestoreChargebackRecovery) {
            $balance = $this->balance;

            Assert::assertNotNull($balance, 'a recovery was commanded against a balance no scenario opened');
            Assert::assertSame(self::BALANCE, $target, 'the recovery is addressed to the balance the top-up credited');

            if ($command instanceof RecoverChargeback) {
                $balance->recoverChargeback($command->payment, $command->dispute, $command->claim);
            } else {
                $balance->restoreChargebackRecovery($command->payment, $command->dispute);
            }

            // The balance's own fact is what acknowledges the command, so relay it.
            $this->consumerWork[] = fn() => $this->confirmBalanceDraw();

            return;
        }

        if ($command instanceof SetPaymentDeadline) {
            $this->orders[$target]->setPaymentDeadline($command->deadlineId, $command->deadlineAt);

            return;
        }

        if ($command instanceof ExpireOrder) {
            // The order may refuse: it can have been paid before the saga heard so. A refused
            // command records nothing and relays nothing; an accepted one relays its event.
            try {
                $this->orders[$target]->expire($command->expiredAt);
            } catch (DomainException) {
                $this->refusedCommands[] = $command;

                return;
            }

            $this->consumerWork[] = fn() => $this->deliver(
                new OrderExpired($command->expiredAt),
                OrderId::fromString($target),
            );

            return;
        }

        if ($command instanceof ExpireAuthorization) {
            $this->payments[$target]->expireAuthorization($command->expiredAt);

            return;
        }

        if ($command instanceof VoidAuthorization) {
            $this->payments[$target]->void($command->authorization);
        }
    }

    /** Keep the per-source net the way a real projection would, so the resolver can answer it. */
    private function trackPerSource(string $allocationId, FundingSourceRef $source, Money $delta): void
    {
        $order = $this->allocationOwners[$allocationId] ?? null;

        if ($order === null) {
            return;
        }

        $key = "{$order}|{$source->key()}";
        $this->allocatedPerSource[$key] = ($this->allocatedPerSource[$key] ?? Money::zero(self::CURRENCY))->plus(
            $delta,
        );
    }

    private function allocationFor(string $allocationId): Allocation
    {
        $order = $this->allocationOwners[$allocationId] ?? null;

        Assert::assertNotNull($order, "No allocation stream {$allocationId}.");

        return $this->allocations[$order];
    }

    // -------------------------------------------------------------- Helpers --

    private function placeOrder(string $id, string $amount): void
    {
        $this->orderSequence++;

        $order = Order::draft(
            new DraftOrder(
                OrderId::fromString($id),
                CustomerId::fromString('customer-1'),
                OrderOrigin::Checkout,
                Money::of($amount, self::CURRENCY)->getCurrency(),
            ),
        );
        $order->addLine(
            new OrderLine(
                LineId::fromString("line-{$this->orderSequence}"),
                new None(),
                'A thing worth buying',
                1,
                Money::of($amount, self::CURRENCY),
                [],
                [],
                Money::of($amount, self::CURRENCY),
            ),
        );
        $order->place(Instant::of(self::PLACED_AT));

        $this->orders[$id] = $order;
        $this->allocations[$id] = Allocation::open(
            AllocationId::fromString("alloc-{$id}"),
            OrderId::fromString($id),
            Money::of($amount, self::CURRENCY),
        );
        $this->allocationOwners["alloc-{$id}"] = $id;

        $this->deliver(
            new OrderPlaced(new OrderTotals(Money::of($amount, self::CURRENCY), []), Instant::of(self::PLACED_AT)),
            OrderId::fromString($id),
        );

        $this->drainFundingFacts($id);
    }

    /**
     * Relay whatever the balance aggregate actually recorded back to the sagas.
     *
     * @return bool whether anything was relayed
     */
    private function confirmBalanceDraw(): bool
    {
        $balance = $this->balance;

        if ($balance === null) {
            return false;
        }

        $relayed = false;

        foreach ($balance->releaseEvents() as $event) {
            if ($event instanceof BalanceChargebackRecovered) {
                $this->recoveries[] = $event;
            }

            $this->deliver($event, self::balanceId());
            $relayed = true;
        }

        return $relayed;
    }

    /**
     * Keep relaying funding facts until the flow goes quiet, exactly as a real outbox pump
     * would.
     *
     * One round is not enough, because a saga's own output feeds it: placing money that
     * outran its order produces an allocation fact, and acknowledging THAT fact is where a
     * balance draw staged behind it gets put — which produces a balance fact, which produces
     * another allocation. A single pass would leave the last of those undelivered and the
     * scenario asserting on a half-run flow.
     */
    private function drainFundingFacts(string $order): void
    {
        for ($round = 0; $round < self::MAX_FUNDING_ROUNDS; $round++) {
            $balance = $this->confirmBalanceDraw();

            if (!$this->confirmAllocations() && !$balance) {
                break;
            }
        }

        $this->recomputePaidState($order);
    }

    private static function balanceId(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString(self::BALANCE);
    }

    /**
     * The lender's advance, recorded on its own stream and delivered to the sagas.
     *
     * @param list<OrderId> $orders
     */
    private function advance(array $orders, string $amount): void
    {
        $this->beginStep();
        $this->advanceOrders = $orders;
        $this->lastAdvance = [$orders, $amount];

        $this->deliver(
            new LenderAdvanceFunded(
                Provider::fromString('acme_lender'),
                new Vector($orders),
                Money::of($amount, self::CURRENCY),
                new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
                TransactionId::fromString('txn-advance'),
                Instant::of(self::PLACED_AT + 86_400),
            ),
            self::advanceId(),
            'evt-funded',
        );
    }

    private function clawBack(string $amount): void
    {
        $this->beginStep();

        Assert::assertNotEmpty($this->advanceOrders, 'No advance has been delivered.');

        $this->deliver(
            new LenderAdvanceClawbackRecorded(
                TransactionId::fromString('txn-clawback'),
                Money::of($amount, self::CURRENCY),
                new ExternalRef(Provider::fromString('acme_lender'), 'advance_clawback', 'cb_1'),
                new Vector($this->advanceOrders),
                Instant::of(self::PLACED_AT + (90 * 86_400)),
            ),
            self::advanceId(),
            'evt-clawback',
        );
    }

    /**
     * A suspension fact as the order just recorded it: at the order's version now, under an
     * event id of its own, so it can be delivered again exactly.
     *
     * @return array{object, int, non-empty-string, Instant}
     */
    private function orderFact(object $fact, Instant $recordedAt): array
    {
        $version = $this->orders['order-1']->aggregateRootVersion();

        return [$fact, $version, "evt-order-1-v{$version}", $recordedAt];
    }

    /**
     * @param array{object, int, non-empty-string, Instant} $fact
     */
    private function deliverOrderFact(array $fact): void
    {
        [$payload, $version, $eventId, $recordedAt] = $fact;

        $this->deliver($payload, OrderId::fromString('order-1'), $eventId, $recordedAt, version: $version);
    }

    private static function advanceId(): LenderAdvanceId
    {
        return LenderAdvanceId::fromString('advance-1');
    }

    /** Relay the allocation facts the aggregates recorded back to the sagas. */
    /**
     * @return bool whether anything was relayed
     */
    private function confirmAllocations(): bool
    {
        $relayed = false;

        foreach ($this->allocations as $order => $allocation) {
            $stream = "alloc-{$order}";

            foreach ($allocation->releaseEvents() as $event) {
                $this->deliver(
                    $event,
                    AllocationId::fromString($stream),
                    causation: $this->causations[$stream] ?? null,
                );
                $relayed = true;
            }
        }

        return $relayed;
    }

    private function confirmReversals(): void
    {
        $this->confirmAllocations();
    }

    /**
     * Deliver a firing back to the process that armed it — the scheduler's job. It goes to
     * the saga, never straight to the order, so the saga can reject a superseded one.
     */
    private function fireDeadline(DeadlineId $deadline): void
    {
        $this->deliver(
            new DeadlineFired($deadline, Instant::of(self::PLACED_AT + (self::PAYMENT_WINDOW_DAYS * 86_400))),
            OrderId::fromString('order-1'),
        );
    }

    private function liveDeadline(): DeadlineId
    {
        $live = null;

        foreach ($this->armed as $scheduled) {
            if (Iter\contains($this->cancelled, $scheduled->id()->value)) {
                continue;
            }

            $live = $scheduled->id();
        }

        Assert::assertNotNull($live, 'No deadline is currently armed.');

        return $live;
    }

    private function unmatchedLine(): SettlementDiscrepancy
    {
        return SettlementDiscrepancy::unmatchedLine(
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_unknown'),
                Money::of('100.00', self::CURRENCY),
                Money::of('2.50', self::CURRENCY),
            ),
        );
    }

    private function assertRemaining(string $order, string $amount): void
    {
        $remaining = $this->allocations[$order]->remaining();

        // Compared as strings: Assert::assertTrue() cannot describe its failure outside a
        // PHPUnit run, so a false comparison would surface as an error rather than a failure.
        Assert::assertSame(
            (string) Money::of($amount, self::CURRENCY),
            (string) $remaining,
            "Expected {$amount} remaining on {$order}, got {$remaining}.",
        );
    }

    private function settlement(): OrderSettlementProcess
    {
        $process = $this->loadProcess(OrderSettlementProcess::class, 'order-1');

        Assert::assertInstanceOf(OrderSettlementProcess::class, $process);

        return $process;
    }

    private function advanceSaga(): LenderAdvanceProcess
    {
        $process = $this->loadProcess(LenderAdvanceProcess::class, 'advance-1');

        Assert::assertInstanceOf(LenderAdvanceProcess::class, $process);

        return $process;
    }

    private function reconciliation(): SettlementReconciliationProcess
    {
        $process = $this->loadProcess(SettlementReconciliationProcess::class, 'settlement-1');

        Assert::assertInstanceOf(SettlementReconciliationProcess::class, $process);

        return $process;
    }

    /**
     * @param class-string<ProcessManager> $type
     */
    private function loadProcess(string $type, ?string $scope): ?ProcessManager
    {
        $key = new ProcessStateKey(
            $type::type(),
            TenantId::fromString(self::TENANT),
            CorrelationId::fromString(self::CORRELATION),
            $scope,
        );

        return $this->store->load($key)->unwrapOr(null)?->process;
    }

    /**
     * Start a fresh step. One domain event fans out to several sagas, so a step collects
     * every reaction it caused — but never an earlier step's.
     */
    private function beginStep(): void
    {
        $this->stepReactions = [];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    private function commandsOfType(string $type): array
    {
        /** @var list<T> $matching */
        $matching = [];

        foreach ($this->stepReactions as $reaction) {
            foreach ($reaction->commands() as $addressed) {
                if (!$addressed->command instanceof $type) {
                    continue;
                }

                $matching[] = $addressed->command;
            }
        }

        return $matching;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    private function deadlinesOfType(string $type): array
    {
        /** @var list<T> $matching */
        $matching = [];

        foreach ($this->stepReactions as $reaction) {
            foreach ($reaction->deadlines() as $instruction) {
                if (!$instruction instanceof $type) {
                    continue;
                }

                $matching[] = $instruction;
            }
        }

        return $matching;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    private function notificationsOfType(string $type): array
    {
        /** @var list<T> $matching */
        $matching = [];

        foreach ($this->stepReactions as $reaction) {
            foreach ($reaction->notifications() as $notification) {
                if (!$notification instanceof $type) {
                    continue;
                }

                $matching[] = $notification;
            }
        }

        return $matching;
    }

    // ------------------------------------------------ Payment flow helpers --

    /**
     * @param non-empty-string $provider a payment stream may not mix providers, so the gateway that
     *                                   will later reference the collection must be named here
     */
    /**
     * @param non-empty-string $payment
     */
    private function initiatePayment(
        MethodFamily $family,
        string $amount,
        string $provider,
        string $payment = self::PAYMENT,
    ): void {
        $money = Money::of($amount, self::CURRENCY);
        $order = Some(OrderId::fromString('order-1'));

        $this->payments[$payment] = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString($payment),
                $family,
                $money,
                Provider::fromString($provider),
                $order,
                new None(),
            ),
        );
        $this->deliver(
            new PaymentInitiated($family, $money, Provider::fromString($provider), $order, new None()),
            PaymentId::fromString($payment),
        );
    }

    /**
     * The first payment of a scenario is `payment-1`, which every dispute and refund step refers
     * to. A customer paying again opens a payment stream of its own.
     *
     * @return non-empty-string
     */
    private function nextPaymentId(): string
    {
        $count = Iter\count($this->payments);

        return $count === 0 ? self::PAYMENT : 'payment-' . ($count + 1);
    }

    private function decline(): GatewayError
    {
        return new GatewayError(
            Provider::fromString('stripe'),
            'card_declined',
            'The card was declined.',
            true,
            new None(),
        );
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    private function declinePayment(string $gatewayEventId): void
    {
        $error = $this->decline();

        $this->payments[self::PAYMENT]->fail($error, $gatewayEventId);
        $this->deliver(
            new PaymentFailed($error, $gatewayEventId),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: Instant::of(self::PLACED_AT + 120),
        );
    }

    private function captureAuthorization(string $amount, string $gatewayEventId): void
    {
        $money = Money::of($amount, self::CURRENCY);
        $occurredAt = Instant::of(self::PLACED_AT + 120);

        $this->payments[self::PAYMENT]->capture($money, $this->authorizationRef(), $gatewayEventId, $occurredAt);
        $this->deliver(
            new PaymentCaptured($money, $this->authorizationRef(), $gatewayEventId, $occurredAt),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: $occurredAt,
        );
        $this->settleAllocations();
    }

    /**
     * A one-shot charge: captured straight out of `Initiated`, with no authorization behind
     * it and no mandate — the lifecycle shape that leaves this saga as the only owner of the
     * resulting allocation.
     *
     * @param non-empty-string $payment
     * @param non-empty-string $gatewayEventId
     */
    private function captureInstantCharge(string $payment, string $amount, string $gatewayEventId): void
    {
        $money = Money::of($amount, self::CURRENCY);
        $occurredAt = Instant::of(self::PLACED_AT + 120);

        $this->payments[$payment]->capture($money, $this->chargeRef(), $gatewayEventId, $occurredAt);
        $this->deliver(
            new PaymentCaptured($money, $this->chargeRef(), $gatewayEventId, $occurredAt),
            PaymentId::fromString($payment),
            recordedAt: $occurredAt,
        );
        $this->settleAllocations();
    }

    private function confirmCollection(Instant $at): void
    {
        $money = $this->payments[self::PAYMENT]->amount();

        $this->payments[self::PAYMENT]->confirm($money, $this->collectionRef(), 'gw-confirmation-1', $at);
        $this->deliver(
            new PaymentConfirmed($money, $this->collectionRef(), 'gw-confirmation-1', $at),
            PaymentId::fromString(self::PAYMENT),
            recordedAt: $at,
        );
        $this->settleAllocations();
    }

    private function settleAllocations(): void
    {
        $this->confirmAllocations();
        $this->recomputePaidState('order-1');
    }

    /**
     * Fire back the deadline armed for one purpose, exactly as the DeadlineScheduler port would.
     */
    private function fireArmed(string $purpose, Instant $firedAt): void
    {
        $matching = Vec\filter($this->armed, static fn(ScheduleDeadline $armed): bool => Byte\contains(
            $armed->id()->value,
            $purpose,
        ));

        Assert::assertNotEmpty($matching, "No deadline was armed for {$purpose}.");

        $last = $matching[Iter\count($matching) - 1];
        $this->beginStep();

        // A firing is routed to every instance in the workflow and validated against the id each
        // process holds, so the stream it arrives on is immaterial — the id is what identifies it.
        $this->deliver(new DeadlineFired($last->id(), $firedAt), OrderId::fromString('order-1'), recordedAt: $firedAt);
    }

    private function authorizationRef(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');
    }

    private function chargeRef(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    private function collectionRef(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('gocardless'), 'collection', 'pm_1');
    }
}
