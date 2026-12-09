<?php

declare(strict_types=1);

/*
 * Example 8: an effect that keeps failing.
 *
 * Example 5 ran the integration loop with nothing going wrong. Here the deadline scheduler is down
 * while the first of two orders is placed, so arming that order's payment deadline fails every
 * time it is tried. The reference effect applier shows the policy docs/integration.md asks for:
 *
 * - a failure is retried a bounded number of times and then parked, with its attempts and its
 *   last error, where an operator can see it;
 * - the parked effect holds back the rest of its own process: the first order's captured payment
 *   is not allocated ahead of a deadline that was never armed;
 * - every other process keeps applying, so the second order is placed, paid and settled as if
 *   nothing were wrong;
 * - once the scheduler is back, retrying the parked process applies the stuck effect and then
 *   everything that waited behind it, in order, and the first order ends up paid.
 *
 *     php examples/08-failure-handling.php
 */

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Examples\Support\CommandHandler;
use JoelButcher\Billing\Examples\Support\EffectApplier;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Examples\Support\OnEvent;
use JoelButcher\Billing\Examples\Support\ProcessRunner;
use JoelButcher\Billing\Examples\Support\ReadModel;
use JoelButcher\Billing\Examples\Support\SagaFactory;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\InMemory\InMemoryDeadlineScheduler;
use JoelButcher\Billing\Testing\InMemory\InMemoryProcessStateStore;
use JoelButcher\Billing\Testing\InMemory\ScheduledDeadline;

use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

require_once __DIR__ . '/support/bootstrap.php';
require_once __DIR__ . '/support/ProcessRunner.php';

// --- Wiring --------------------------------------------------------------------------------

$billing = new InMemoryBilling(correlationId: 'checkout-1');
$orders = $billing->orders();
$payments = $billing->payments();
$allocations = $billing->allocations();

$sagas = SagaFactory::shipped(
    paymentWindow: Duration::ofDays(7),
    authorizationWindow: Duration::ofDays(7),
    confirmationWindow: Duration::ofDays(5),
    evidenceWindow: Duration::ofDays(10),
    refundGatewayWindow: Duration::ofDays(3),
);
$store = new InMemoryProcessStateStore($sagas->restore(...));
$readModel = new ReadModel();
$deadlines = new InMemoryDeadlineScheduler();

// The fault: a deadline scheduler that is unreachable while `$down` is true. Any infrastructure
// error would do; what matters is that it is not a refusal, so it may well succeed later.
$scheduler = new class($deadlines) implements DeadlineScheduler {
    public bool $down = false;

    public function __construct(
        private readonly DeadlineScheduler $inner,
    ) {}

    public function schedule(DeadlineId $id, Instant $at, object $command): void
    {
        $this->down
            ? throw new RuntimeException('deadline scheduler unreachable')
            : $this->inner->schedule($id, $at, $command);
    }

    public function cancel(DeadlineId $id): void
    {
        $this->down ? throw new RuntimeException('deadline scheduler unreachable') : $this->inner->cancel($id);
    }
};

$effects = new EffectApplier(
    new CommandHandler($orders, $allocations, $billing->customerBalances()),
    $scheduler,
    $billing->causation,
    static function (object $notification): void {},
    maxAttempts: 3,
);

// Your two handlers, as in example 5: open an allocation for each placed order, and drive the
// order's paid state from its allocation total.
$openAllocation = new OnEvent(OrderPlaced::class, static function (OrderPlaced $placed, Message $message) use (
    $allocations,
): void {
    $order = $message->aggregateRootId();

    if (!$order instanceof OrderId || !$placed->totals->amountDue->isPositive()) {
        return;
    }

    $allocations->persist(Allocation::open(
        AllocationId::fromString('alloc-' . $order->value),
        $order,
        $placed->totals->amountDue,
    ));
});

$markPaid = new OnEvent(AllocationRecorded::class, static function (
    AllocationRecorded $recorded,
    Message $message,
) use ($allocations, $orders): void {
    $allocationId = $message->aggregateRootId();

    if (!$allocationId instanceof AllocationId) {
        return;
    }

    $allocation = $allocations->retrieve($allocationId);
    $order = $orders->retrieve($recorded->obligation->order);
    $allocated = $allocation->totalAllocated();

    $allocated->isLessThan($allocation->obligationTotal())
        ? $order->markPartiallyPaid($allocated)
        : $order->markPaid($allocated);

    $orders->persist($order);
});

$billing->dispatcher->subscribe(
    $readModel,
    $openAllocation,
    $markPaid,
    new ProcessRunner($sagas, $store, $readModel, $effects),
);

$place = static function (string $id) use ($billing, $orders): OrderId {
    $orderId = OrderId::fromString($id);
    $order = Order::draft(
        new DraftOrder($orderId, CustomerId::fromString('cus-42'), OrderOrigin::Checkout, Currency::of('GBP')),
    );
    $order->addLine(
        new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Annual plan',
            1,
            Money::of('60.00', 'GBP'),
            [],
            [],
            Money::of('60.00', 'GBP'),
        ),
    );
    $order->place($billing->clock->instant());
    $orders->persist($order);

    return $orderId;
};

$pay = static function (OrderId $orderId, string $id) use ($billing, $payments): void {
    $acme = Provider::fromString('acme');
    $paymentId = PaymentId::fromString($id);
    $payments->persist(Payment::initiate(
        new InitiatePayment(
            $paymentId,
            MethodFamily::Instant,
            Money::of('60.00', 'GBP'),
            $acme,
            Some($orderId),
            None(),
        ),
    ));

    $payment = $payments->retrieve($paymentId);
    $payment->capture(
        Money::of('60.00', 'GBP'),
        new ExternalRef($acme, 'charge', 'ch_' . $id),
        'evt_' . $id,
        $billing->clock->instant(),
    );
    $payments->persist($payment);
};

$settlementOf = static fn(OrderId $order): ProcessStateKey => new ProcessStateKey(
    OrderSettlementProcess::type(),
    TenantId::single(),
    CorrelationId::fromString('checkout-1'),
    $order->value,
);

// --- The flow ------------------------------------------------------------------------------

// 1. The scheduler goes down, and order A is placed. Its settlement saga commands the payment
//    deadline onto the order (that works) and asks for the deadline to be armed (that fails three
//    times, so it is parked).
$scheduler->down = true;
$orderA = $place('order-a');
$scheduler->down = false;

// 2. The scheduler is back, but nothing retries a parked effect by itself. Order A's payment is
//    captured: its saga decides to allocate it, and the allocation waits behind the parked
//    deadline, because it belongs to the same process.
$pay($orderA, 'pay-a');

// 3. Order B lives in the same tenant and the same checkout, but has its own settlement process.
//    It is placed, paid and allocated while order A's process is parked.
$orderB = $place('order-b');
$pay($orderB, 'pay-b');

$whileParked = [
    'parked' => Psl\Vec\values($effects->parked()),
    'held_back_behind_it' => $effects->heldBack($settlementOf($orderA)),
    'order_a_state' => $orders->retrieve($orderA)->state()->value,
    'order_b_state' => $orders->retrieve($orderB)->state()->value,
];

// 4. An operator sees the alert, confirms the scheduler is healthy and retries the process. The
//    stuck effect applies, then what waited behind it, in order: the deadline is armed, the
//    allocation is recorded, the order is marked paid, and its saga stands the deadline down.
$journalBeforeRetry = Psl\Iter\count($effects->journal());
$retried = $effects->retry($settlementOf($orderA));

// --- What happened -------------------------------------------------------------------------

$summary = [
    'while_parked' => $whileParked,
    'retry_succeeded' => $retried,
    'applied_on_retry' => Psl\Vec\drop($effects->journal(), $journalBeforeRetry),
    'order_a_state' => $orders->retrieve($orderA)->state()->value,
    'order_b_state' => $orders->retrieve($orderB)->state()->value,
    'still_parked' => Psl\Iter\count($effects->parked()),
    'pending_deadlines' => Psl\Vec\map(
        $deadlines->pending(),
        static fn(ScheduledDeadline $deadline): string => $deadline->id->value,
    ),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
