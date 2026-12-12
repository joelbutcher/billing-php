<?php

declare(strict_types=1);

/*
 * Example 1: place an order.
 *
 * The smallest useful thing the package does. Draft an order, price it, place it, and see
 * that placement freezes what the customer owes: the order replays to the same amount from
 * its events, and a placed order refuses to be amended.
 *
 *     php examples/01-place-an-order.php
 */

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Infra\Ordering\Order;

use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;

require_once __DIR__ . '/support/bootstrap.php';

$billing = new InMemoryBilling();
$orders = $billing->orders();

// 1. Draft. An order starts as a draft for one customer in one currency. The origin says
//    what kind of document it is; a checkout is a fresh sale the customer priced themselves.
$orderId = OrderId::fromString('order-1001');

$order = Order::draft(
    new DraftOrder($orderId, CustomerId::fromString('cus-42'), OrderOrigin::Checkout, Currency::of('GBP')),
);

// 2. Add a line. Every figure on a line is yours, frozen as you priced it: the package never
//    recomputes tax from a rate. What it does check is that the figures agree — the line total
//    must equal quantity x unit amount, less line discounts, plus any exclusive tax.
$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-1'),
    externalProductRef: None(),
    description: 'Walking boots',
    quantity: 2,
    unitAmount: Money::of('40.00', 'GBP'),
    lineDiscounts: [],
    taxLines: [new TaxLine('vat_standard', 'VAT 20%', TaxTreatment::Exclusive, Money::of('16.00', 'GBP'))],
    lineTotal: Money::of('96.00', 'GBP'), // 2 x 40.00 + 16.00 exclusive VAT
));

// 3. Apply an order-level discount. It comes off revenue, not off the tax you already stated.
$order->applyDiscount(new DiscountSnapshot(
    externalDiscountRef: None(),
    label: 'Spring sale',
    kind: DiscountKind::Fixed,
    appliedAmount: Money::of('6.00', 'GBP'),
));

// 4. Place. Pricing freezes here: the amount due is fixed from this moment on.
$order->place($billing->clock->instant());
$orders->persist($order);

$amountDue = $order->amountDue()->expect('a placed order always has a frozen amount due');

// The billing.order.placed event carries the full breakdown the ledger needs: the gross amount due
// and the tax inside it, totalled per tax code.
$totals = $billing->log->last(OrderPlaced::class)->totals;

// 5. Replay. Retrieving the order rebuilds it from its events alone; nothing else is stored.
$replayed = $orders->retrieve($orderId);
$replayedAmountDue = $replayed->amountDue()->expect('the replayed order was placed');

// 6. Try to amend it. A placed order is a commitment, so its lines are frozen. The refusal is
//    a DomainException, and it records nothing: the order is exactly as it was.
$refusal = null;

try {
    $replayed->addLine(
        new OrderLine(
            LineId::fromString('line-2'),
            None(),
            'Gaiters',
            1,
            Money::of('15.00', 'GBP'),
            [],
            [],
            Money::of('15.00', 'GBP'),
        ),
    );
} catch (DomainException $exception) {
    $refusal = $exception->getMessage();
}

$summary = [
    'order_state' => $replayed->state()->value,
    'amount_due' => (string) $amountDue,
    'tax_total' => (string) $totals->taxTotal(),
    'net_of_tax' => (string) $totals->netOfTax(),
    'replayed_amount_due' => (string) $replayedAmountDue,
    'events' => $billing->log->eventTypes(),
    'amend_after_placing' => $refusal,
];

print_when_run_directly(__FILE__, $summary);

return $summary;
