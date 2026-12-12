<?php

declare(strict_types=1);

/*
 * Example 7: refund part of a paid order.
 *
 * Starting from a paid 60.00 order (the flow of example 2), refund 20.00 to the card:
 *
 * - the request is checked against how much of the charge is still refundable and comes back
 *   as a Result: Ok(refund), or Err(RefundRejection) when it would refund too much;
 * - the refund goes to the gateway, whose acknowledgement is recorded on the refund;
 * - when the provider reports it paid out, the refund succeeds and produces the ledger
 *   transaction that reverses the income;
 * - the allocation gives back what was refunded, and the order is marked partially refunded.
 *
 * In an application RefundProcess commands the allocation reversal once the gateway has paid
 * out; it is written out here so you can see it.
 *
 *     php examples/07-refund.php
 */

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Examples\Support\PaidOrder;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeRefundGateway;
use Psl\Iter;

use function JoelButcher\Billing\Examples\Support\journal_rows;
use function JoelButcher\Billing\Examples\Support\print_when_run_directly;

require_once __DIR__ . '/support/bootstrap.php';
require_once __DIR__ . '/support/PaidOrder.php';

$billing = new InMemoryBilling();
$paid = PaidOrder::in($billing, amount: '60.00');
$refunds = $billing->refunds();
$gateway = new FakeRefundGateway($paid->provider, $billing->clock);

// Which charge is being refunded: the payment, the ledger transaction its capture produced, and
// the provider's reference for it.
$charge = RefundedCharge::of($paid->payment, $paid->chargeTransaction, $paid->chargeReference);

// --- 1. Request the refund -----------------------------------------------------------------
//
// How much has already been refunded on this charge comes from your own read model. The check
// happens at request time against the figures you pass, so two concurrent requests against the
// same charge could each pass: serialise refund requests per charge in your application.

$refundAmount = Money::of('20.00', 'GBP');

$refund = Refund::request(new RequestRefund(
    refundId: RefundId::fromString('refund-1'),
    charge: $charge,
    amount: $refundAmount,
    reason: RefundReason::CustomerRequest,
    refundability: new ChargeRefundability(capturedAmount: $paid->amount, alreadyRefundedTotal: Money::zero('GBP')),
    route: RefundRoute::toGateway(),
))->expect('20.00 of an unrefunded 60.00 charge is refundable');

// --- 2. Send it to the gateway -------------------------------------------------------------

$ack = $gateway
    ->refund($paid->chargeReference, $refundAmount, RefundReason::CustomerRequest)
    ->expect('the fake gateway acknowledges by default');
$refund->submitToGateway($ack);
$refunds->persist($refund);

// --- 3. The provider reports the refund paid out -------------------------------------------
// The webhook names the provider's refund reference. It settles the refund even if the
// acknowledgement above was never recorded, and a redelivery of it changes nothing.

$refund = $refunds->retrieve(RefundId::fromString('refund-1'));
$refund->succeedFromGateway($ack->ref, TransactionId::fromString('txn-refund-1'), $billing->clock->instant());
$refunds->persist($refund);

// A succeeded refund produces exactly one ledger transaction; a failed one produces none.
$transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
$refundEntry = PostingPolicies::default()->post($transaction, new DefaultChartOfAccounts());

$ledger = $billing->ledgers()->retrieve($paid->ledger);
$ledger->recordTransaction($transaction, $refundEntry)->expect('the accounting period is open');
$billing->ledgers()->persist($ledger);

// --- 4. Give the money back in the allocation, and update the order ------------------------

$allocation = $billing->allocations()->retrieve($paid->allocation);
$allocation->reverse(
    FundingSourceRef::capturedPayment($paid->payment->value),
    ObligationRef::forOrder($paid->order),
    $refundAmount,
);
$billing->allocations()->persist($allocation);

$order = $billing->orders()->retrieve($paid->order);
$order->markPartiallyRefunded($refundAmount);
$billing->orders()->persist($order);

// --- 5. Ask for more than is left ----------------------------------------------------------
//
// 20.00 of the 60.00 is now refunded, so 40.00 remains. Asking for 50.00 is an everyday
// mistake, not a bug: it comes back as a value, and no refund stream is created.

$overCap = Refund::request(new RequestRefund(
    refundId: RefundId::fromString('refund-2'),
    charge: $charge,
    amount: Money::of('50.00', 'GBP'),
    reason: RefundReason::CustomerRequest,
    refundability: new ChargeRefundability($paid->amount, alreadyRefundedTotal: $refundAmount),
    route: RefundRoute::toGateway(),
))->match(
    static fn(RefundRejection $rejection): string => $rejection->reason->value,
    static fn(Refund $accepted): string => 'accepted',
);

$summary = [
    'refund_state' => $refunds->retrieve(RefundId::fromString('refund-1'))->state()->value,
    'transaction_type' => $transaction->type->wireName(),
    'refund_entry' => journal_rows($refundEntry),
    'allocated_after_refund' => (string) $allocation->totalAllocated(),
    'order_state' => $billing->orders()->retrieve($paid->order)->state()->value,
    'over_cap_request' => $overCap,
    'gateway_refunds' => Iter\count($gateway->refunds()),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
