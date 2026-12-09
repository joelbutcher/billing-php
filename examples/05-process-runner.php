<?php

declare(strict_types=1);

/*
 * Example 5: a working integration loop.
 *
 * Example 2 allocated the captured money by hand. In an application you do not: the ten
 * shipped sagas decide those steps, and a runner you own carries them out. This example wires
 * the reference runner from examples/support and lets it work:
 *
 * - every recorded event is delivered to the read model, to two small handlers of your own,
 *   and to the runner;
 * - the runner finds the sagas subscribed to the event, loads their state, resolves the facts
 *   they ask for, saves their new state with their effects, and applies the effects in order;
 * - so when the card payment is captured, OrderSettlementProcess commands the allocation, and
 *   your paid-state handler marks the order paid. Nobody writes "allocate" by hand;
 * - the settlement saga stays open while the order is paid, in case a chargeback takes the
 *   money back, and closes when the order is completed.
 *
 * What stays yours, and is shown here as two handlers: opening the allocation when an order
 * is placed, and turning the allocation's total into the order's paid state.
 *
 *     php examples/05-process-runner.php
 */

use Brick\DateTime\Duration;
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
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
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

// Every saga, built through one factory so the five that need a time window get the one you
// chose. The package's in-memory state store saves each saga's state() and rebuilds the saga
// through the same factory when it loads it, as a database-backed store would.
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

/** @var list<object> $notifications */
$notifications = [];
$effects = new EffectApplier(
    new CommandHandler($orders, $allocations, $billing->customerBalances()),
    $deadlines,
    $billing->causation,
    static function (object $notification) use (&$notifications): void {
        $notifications[] = $notification;
    },
);

// Your handler: an order that has been placed needs somewhere to allocate money to. The sagas
// do not open allocations; they only route money to the ones you opened.
$openAllocation = new OnEvent(OrderPlaced::class, static function (OrderPlaced $placed, Message $message) use (
    $allocations,
): void {
    $order = $message->aggregateRootId();

    if (!$order instanceof OrderId || !$placed->totals->amountDue->isPositive()) {
        return; // a zero-value order has nothing to collect, and the saga settles it at once
    }

    $allocations->persist(Allocation::open(
        AllocationId::fromString('alloc-' . $order->value),
        $order,
        $placed->totals->amountDue,
    ));
});

// Your handler: the order's paid state follows its allocation total. Nothing in the package
// drives it, so this is where "paid" is decided.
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
    $due = $allocation->obligationTotal();
    $allocated = $allocation->totalAllocated();

    match (true) {
        $allocated->isZero() => $order->markUnpaid(),
        $allocated->isLessThan($due) => $order->markPartiallyPaid($allocated),
        default => $order->markPaid($allocated),
    };

    $orders->persist($order);
});

// Delivery order: projections first, so facts are current; then your handlers; then sagas.
$billing->dispatcher->subscribe(
    $readModel,
    $openAllocation,
    $markPaid,
    new ProcessRunner($sagas, $store, $readModel, $effects),
);

// --- The flow ------------------------------------------------------------------------------

// 1. The customer checks out.
$orderId = OrderId::fromString('order-1001');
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
// The settlement saga has now armed a payment deadline and asked the order to record it.

// 2. A card payment is started for the order.
$acme = Provider::fromString('acme');
$paymentId = PaymentId::fromString('pay-1');
$payment = Payment::initiate(
    new InitiatePayment($paymentId, MethodFamily::Instant, Money::of('60.00', 'GBP'), $acme, Some($orderId), None()),
);
$payments->persist($payment);

// 3. The provider's webhook reports the capture. No more code of ours runs for it except the
//    two handlers above.
$payment = $payments->retrieve($paymentId);
$payment->capture(
    Money::of('60.00', 'GBP'),
    new ExternalRef($acme, 'charge', 'ch_1'),
    'evt_acme_0001',
    $billing->clock->instant(),
);
$payments->persist($payment);

$settlementKey = new ProcessStateKey(
    OrderSettlementProcess::type(),
    TenantId::single(),
    CorrelationId::fromString('checkout-1'),
    $orderId->value,
);
$paidState = $orders->retrieve($orderId)->state()->value;
$settlementOpenWhilePaid = !$store->load($settlementKey)->expect('the saga ran')->process->isComplete();

// 4. The order is fulfilled. Until now the settlement saga has kept following payments for the
//    order, because a chargeback could still take the money back; completing the order is what
//    lets it close.
$order = $orders->retrieve($orderId);
$order->complete();
$orders->persist($order);

// --- What happened -------------------------------------------------------------------------

$settlement = $store->load($settlementKey)->expect('the order settlement saga ran for this order');

$summary = [
    'order_state' => $paidState,
    'settlement_saga_open_while_paid' => $settlementOpenWhilePaid,
    'order_state_after_fulfilment' => $orders->retrieve($orderId)->state()->value,
    'allocated' => (string) $allocations->retrieve(AllocationId::fromString('alloc-order-1001'))->totalAllocated(),
    'effects_applied' => $effects->journal(),
    'settlement_saga_complete' => $settlement->process->isComplete(),
    'settlement_saga_version' => $settlement->version,
    'pending_deadlines' => Psl\Vec\map(
        $deadlines->pending(),
        static fn(ScheduledDeadline $deadline): string => $deadline->id->value,
    ),
    'notifications' => Psl\Iter\count($notifications),
    'events' => $billing->log->eventTypes(),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
