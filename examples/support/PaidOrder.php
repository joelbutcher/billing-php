<?php

declare(strict_types=1);

/*
 * A paid order to start from: the flow of examples/02-pay-an-order.php, condensed into one
 * call so later examples can begin where it ends. Read example 2 for the explanation.
 */

namespace JoelButcher\Billing\Examples\Support;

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
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

final readonly class PaidOrder
{
    private function __construct(
        public OrderId $order,
        public PaymentId $payment,
        public AllocationId $allocation,
        public LedgerId $ledger,
        public Provider $provider,
        public Money $amount,
        public ExternalRef $chargeReference,
        public TransactionId $chargeTransaction,
    ) {}

    public static function in(InMemoryBilling $billing, string $amount = '60.00'): self
    {
        $order = OrderId::fromString('order-1001');
        $payment = PaymentId::fromString('pay-1');
        $allocation = AllocationId::fromString('alloc-order-1001');
        $ledger = LedgerId::fromString('ledger-main');
        $acme = Provider::fromString('acme');
        $money = Money::of($amount, 'GBP');
        $chargeReference = new ExternalRef($acme, 'charge', 'ch_1');
        $chargeTransaction = TransactionId::fromString('txn-charge-1');
        $now = $billing->clock->instant();

        $draft = Order::draft(
            new DraftOrder($order, CustomerId::fromString('cus-42'), OrderOrigin::Checkout, Currency::of('GBP')),
        );
        $draft->addLine(new OrderLine(LineId::fromString('line-1'), None(), 'Annual plan', 1, $money, [], [], $money));
        $draft->place($now);
        $billing->orders()->persist($draft);

        $billing->allocations()->persist(Allocation::open($allocation, $order, $money));

        $attempt = Payment::initiate(
            new InitiatePayment($payment, MethodFamily::Instant, $money, $acme, Some($order), None()),
        );
        $attempt->capture($money, $chargeReference, 'evt_acme_0001', $now);
        $billing->payments()->persist($attempt);

        $funded = $billing->allocations()->retrieve($allocation);
        $funded->allocate(FundingSourceRef::capturedPayment($payment->value), $money, FundingCapacity::exactly($money));
        $billing->allocations()->persist($funded);

        $paid = $billing->orders()->retrieve($order);
        $paid->markPaid($funded->totalAllocated());
        $billing->orders()->persist($paid);

        $chart = new DefaultChartOfAccounts();
        $books = Ledger::open($ledger);
        $placed = $billing->log->last(OrderPlaced::class);
        $placement = JournalSource::fromEvent('billing.order.placed:' . $order->value);
        $books
            ->recordEntry(
                $placement,
                new DefaultPlacementPolicy()
                    ->postPlacement($placement, $placed->placedAt, $placed->totals, $chart)
                    ->expect('a positive order produces a placement entry'),
            )
            ->expect('the accounting period is open');

        $charge = PaymentTransactionFactory::fromCaptured(
            $billing->log->last(PaymentCaptured::class),
            $chargeTransaction,
            $payment,
        );
        $books
            ->recordTransaction($charge, PostingPolicies::default()->post($charge, $chart))
            ->expect('the accounting period is open');
        $billing->ledgers()->persist($books);

        return new self($order, $payment, $allocation, $ledger, $acme, $money, $chargeReference, $chargeTransaction);
    }
}
