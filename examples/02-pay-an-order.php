<?php

declare(strict_types=1);

/*
 * Example 2: pay an order.
 *
 * The walk-through from docs/getting-started.md, end to end and with no framework or
 * database: place an order, open the allocation that tracks what is owed, charge a card
 * through a fake gateway, record the capture the way a webhook would, allocate the captured
 * money to the order, mark the order paid from the allocation total, and post both journal
 * entries to the ledger.
 *
 * In production, the allocation step is decided for you by OrderSettlementProcess; see
 * examples/05-process-runner.php. Here every step is written out so you can see it.
 *
 *     php examples/02-pay-an-order.php
 */

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use JoelButcher\Billing\Testing\Fakes\Gateway\SimpleGatewayRegistry;
use Superscript\Monads\Option\Some;

use function JoelButcher\Billing\Examples\Support\journal_rows;
use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

require_once __DIR__ . '/support/bootstrap.php';

// --- Wiring --------------------------------------------------------------------------------

$billing = new InMemoryBilling();
$orders = $billing->orders();
$payments = $billing->payments();
$allocations = $billing->allocations();
$ledgers = $billing->ledgers();

// A gateway is registered per capability, never looked up by brand. The fake records what
// it was asked to do and acknowledges by default.
$acme = Provider::fromString('acme');
$gateways = new SimpleGatewayRegistry()->register(
    SupportsInstantCharge::class,
    new FakeInstantChargeGateway($acme, $billing->clock),
);

// --- 1. Place the order --------------------------------------------------------------------

$orderId = OrderId::fromString('order-1001');

$order = Order::draft(
    new DraftOrder($orderId, CustomerId::fromString('cus-42'), OrderOrigin::Checkout, Currency::of('GBP')),
);
$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-1'),
    externalProductRef: None(),
    description: 'Annual plan',
    quantity: 1,
    unitAmount: Money::of('50.00', 'GBP'),
    lineDiscounts: [],
    taxLines: [new TaxLine('vat_standard', 'VAT 20%', TaxTreatment::Exclusive, Money::of('10.00', 'GBP'))],
    lineTotal: Money::of('60.00', 'GBP'),
));
$order->place($billing->clock->instant());
$orders->persist($order);

$amountDue = $order->amountDue()->expect('a placed order has a frozen amount due');

// --- 2. Open the allocation ----------------------------------------------------------------
//
// The allocation, not the payment, decides whether the order is paid. It is the record of
// which funding sources cover which obligation, so it opens for the frozen amount due.

$allocationId = AllocationId::fromString('alloc-order-1001');
$allocation = Allocation::open($allocationId, $orderId, $amountDue);
$allocations->persist($allocation);

// --- 3. Start a payment and charge the card ------------------------------------------------
//
// A payment is one attempt through one provider. It names the order it is meant to fund.

$paymentId = PaymentId::fromString('pay-1');
$card = new ExternalRef($acme, 'payment_method', 'pm_card_visa');

$payment = Payment::initiate(new InitiatePayment(
    paymentId: $paymentId,
    family: MethodFamily::Instant,
    amount: $amountDue,
    provider: $acme,
    orderId: Some($orderId),
    paymentMethod: Some(new PaymentMethodToken($card)),
));
$payments->persist($payment);

$gateway = $gateways->forCapability(SupportsInstantCharge::class, $acme);

// A decline would come back as Err(GatewayError) — a value, not an exception. See example 3.
$ack = $gateway
    ->charge(new ChargeRequest(
        amount: $amountDue,
        paymentMethod: $card,
        customer: None(),
        description: new Some('Order order-1001'),
        idempotencyKey: IdempotencyKey::fromString('charge:pay-1'),
    ))
    ->expect('the fake gateway acknowledges by default');

// --- 4. Record the capture, as the webhook would -------------------------------------------
//
// An acknowledgement is not money: it only means the provider accepted the instruction and
// gave you a reference. The money is real when the provider says so, usually by webhook. The
// provider's event id makes a redelivered webhook harmless.

$payment = $payments->retrieve($paymentId);
$payment->capture($amountDue, $ack->ref, 'evt_acme_0001', $billing->clock->instant());
$payments->persist($payment);

// --- 5. Allocate the captured money to the order -------------------------------------------
//
// In production OrderSettlementProcess decides this and hands you an AllocateFunding command.

$allocation = $allocations->retrieve($allocationId);
$allocation->allocate(
    FundingSourceRef::capturedPayment($paymentId->value),
    $amountDue,
    FundingCapacity::exactly($amountDue),
);
$allocations->persist($allocation);

// --- 6. Mark the order paid from the allocation total --------------------------------------
//
// Your handler does this, from the allocation's own total. Zero is its own command: an order
// with nothing allocated is unpaid, not partially paid.

$allocated = $allocation->totalAllocated();
$order = $orders->retrieve($orderId);

match (true) {
    $allocated->isZero() => $order->markUnpaid(),
    $allocated->isLessThan($amountDue) => $order->markPartiallyPaid($allocated),
    default => $order->markPaid($allocated),
};

$orders->persist($order);

// --- 7. Post to the ledger -----------------------------------------------------------------
//
// Two entries. Placement raises the receivable and splits revenue from the tax you owe.
// The capture is a `charge` transaction: money now sits with the gateway, and the receivable
// is cleared.

$chart = new DefaultChartOfAccounts();
$ledgerId = LedgerId::fromString('ledger-main');
$ledger = Ledger::open($ledgerId);

$placed = $billing->log->last(OrderPlaced::class);
$placementSource = JournalSource::fromEvent('billing.order.placed:' . $orderId->value);
$placementEntry = new DefaultPlacementPolicy()
    ->postPlacement($placementSource, $placed->placedAt, $placed->totals, $chart)
    ->expect('an order with something to pay always produces a placement entry');

$ledger->recordEntry($placementSource, $placementEntry)->expect('the accounting period is open');

$captured = $billing->log->last(PaymentCaptured::class);
$charge = PaymentTransactionFactory::fromCaptured($captured, TransactionId::fromString('txn-charge-1'), $paymentId);
$chargeEntry = PostingPolicies::default()->post($charge, $chart);

$ledger->recordTransaction($charge, $chargeEntry)->expect('the accounting period is open');
$ledgers->persist($ledger);

// --- Summary -------------------------------------------------------------------------------

$summary = [
    'order_state' => $orders->retrieve($orderId)->state()->value,
    'payment_state' => $payments->retrieve($paymentId)->state()->value,
    'amount_due' => (string) $amountDue,
    'allocated' => (string) $allocation->totalAllocated(),
    'remaining' => (string) $allocation->remaining(),
    'gateway_reference' => $ack->ref->id,
    'placement_entry' => journal_rows($placementEntry),
    'charge_entry' => journal_rows($chargeEntry),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
