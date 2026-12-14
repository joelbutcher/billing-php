<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalTime;
use Brick\DateTime\TimeZone;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund as RefundTransaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineStatus;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\PlacementEntry;
use JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use Psl\Iter;
use Psl\Str;
use Psl\Vec;

use function Superscript\Monads\Option\None;

/**
 * Acceptance steps for a marketplace collecting as each seller's agent, business
 * invoicing on credit terms, charges billed in EUR and paid out in GBP, and
 * refund webhooks that arrive late, twice or out of order.
 *
 * Every movement goes through production code: the agency posting policy
 * and the placement's own stream for sellers' shares, the remittance factory for
 * seller payouts, the allocation aggregate for invoices, the placement and default
 * posting policies for the merchant's books, the settlement aggregate for payout
 * reports and the refund aggregate for refund outcomes. Where the core has no
 * path for a movement, a step takes the closest one it has and the assertion
 * states the outcome the movement needs.
 */
final class MarketplaceInvoicingContext implements Context
{
    private const string PROVIDER = 'stripe';

    private ?InMemoryMessageRepository $ledgerMessages = null;

    /** @var EventSourcedAggregateRootRepository<Ledger>|null */
    private ?EventSourcedAggregateRootRepository $ledgers = null;

    private ?InMemoryMessageRepository $placementMessages = null;

    /** @var EventSourcedAggregateRootRepository<AgencyPlacement>|null */
    private ?EventSourcedAggregateRootRepository $placements = null;

    private ?ChartOfAccounts $chart = null;

    private int $sequence = 0;

    /** @var array<string, string> order => the seller whose share its placement booked */
    private array $placedSellers = [];

    /** @var array<string, list<string>> order => sellers whose share found the order's placement already taken */
    private array $displacedSellers = [];

    /** @var array<string, Transaction> order => the last refund handled against its placement */
    private array $lastRefunds = [];

    /** @var array<string, AgencyReversalOutcome> order => the outcome that refund first recorded */
    private array $firstOutcomes = [];

    private ?AgencyReversalOutcome $replayedOutcome = null;

    /** @var array<string, Allocation> invoice => its allocation */
    private array $invoices = [];

    /** @var array<string, string> "payment>invoice" => why the allocation was refused */
    private array $allocationRefusals = [];

    /** @var array<string, Money> payment => the amount it captured */
    private array $captured = [];

    /** @var array<string, Money> payment => everything it has offered to invoices so far */
    private array $funded = [];

    /** @var array<string, bool> "payment>invoice" => whether the attempt asked for more than the capture had left */
    private array $beyondCapture = [];

    /** @var array<string, Transaction> charge => the charge recorded in the ledger */
    private array $charges = [];

    private ?Settlement $settlement = null;

    /** @var array<string, Refund> */
    private array $refunds = [];

    private ?Throwable $refusal = null;

    // --- Marketplace ---------------------------------------------------------

    #[Given("a marketplace that sells as each seller's agent")]
    public function aMarketplaceOnTheAgencyChart(): void
    {
        $this->open(new AgencyChartOfAccounts());
    }

    /**
     * What a consumer's placement handler does for one seller's share of an order:
     * post the split to the ledger and book it on the order's placement stream. A
     * stream that already holds a booking cannot take a second one, so the seller
     * is noted as having nowhere to book.
     */
    #[Given(
        'order :order from seller :seller comes to :total GBP, which is :onward GBP for the seller, :commission GBP commission and :vat GBP VAT on the commission',
    )]
    public function theOrderOwesTheSeller(
        string $order,
        string $seller,
        string $total,
        string $onward,
        string $commission,
        string $vat,
    ): void {
        if (!Money::of($onward, 'GBP')->plus(Money::of($commission, 'GBP'))->plus(Money::of(
            $vat,
            'GBP',
        ))->isEqualTo(Money::of($total, 'GBP'))) {
            throw new RuntimeException("The parts of order {$order} do not add up to GBP {$total}.");
        }

        $placementId = self::placementId($order);

        if ($this->requirePlacements()->retrieve($placementId)->aggregateRootVersion() > 0) {
            $this->displacedSellers[$order][] = $seller;

            return;
        }

        $placedAt = self::at('2027-01-15');
        $components = new AgencyComponents(
            Provider::fromString($seller),
            Money::of($onward, 'GBP'),
            Money::zero('GBP'),
            Money::of($commission, 'GBP'),
            [new TaxTotal('VAT', Money::of($vat, 'GBP'))],
        );

        $source = JournalSource::fromEvent("billing.order.placed:{$order}");
        $ledger = $this->retrieveLedger();
        $ledger
            ->recordEntry($source, new AgencyPostingPolicy()->postPlacement(
                $source,
                $placedAt,
                $components,
                $this->requireAgencyChart(),
            ))
            ->expect('no accounting period is closed in these scenarios');
        $this->requireLedgers()->persist($ledger);

        $this->requirePlacements()->persist(AgencyPlacement::book($placementId, $components, $placedAt));
        $this->placedSellers[$order] = $seller;
    }

    /** A refund to the buyer's card, decided on the placement's stream and posted from the split it recorded. */
    #[Given('the buyer is refunded :amount GBP of order :order, including :vat GBP of VAT')]
    public function theBuyerIsRefunded(string $amount, string $order, string $vat): void
    {
        $refund = new Transaction(
            $this->nextTransactionId(),
            new RefundTransaction(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString(self::PROVIDER), 'refund', "re_{$order}"),
            new Provenance(ProvenanceType::Refund, "refund-{$order}"),
            self::at('2027-01-20'),
            [new TaxTotal('VAT', Money::of($vat, 'GBP'))],
        );

        $placement = $this->requirePlacements()->retrieve(self::placementId($order));
        $outcome = $placement->reverse($refund)->expect('the refund fits what the placement has left');
        $this->requirePlacements()->persist($placement);

        $ledger = $this->retrieveLedger();
        $ledger
            ->recordTransaction($refund, new AgencyPostingPolicy()->postReversal(
                $refund,
                $outcome->split,
                $this->requireAgencyChart(),
            ))
            ->expect('no accounting period is closed in these scenarios');
        $this->requireLedgers()->persist($ledger);

        $this->lastRefunds[$order] = $refund;
        $this->firstOutcomes[$order] = $outcome;
    }

    #[When("the refund for order :order arrives again, after the seller's share is rebuilt from its stored history")]
    public function thePlacementIsRebuiltAndTheRefundHandledAgain(string $order): void
    {
        $messages = $this->placementMessages ?? throw new RuntimeException('The scenario has no marketplace.');
        $rebuilt = new EventSourcedAggregateRootRepository(
            AgencyPlacement::class,
            $messages,
            classNameInflector: BillingClassNames::inflector(),
        );
        $refund = $this->lastRefunds[$order] ?? throw new RuntimeException("Order {$order} was never refunded.");

        $placement = $rebuilt->retrieve(self::placementId($order));
        $this->replayedOutcome = $placement->reverse($refund)->expect('a redelivered refund is accepted');
        $rebuilt->persist($placement);
    }

    #[Then('it is recognised as a repeat and given the same split as the first time')]
    public function theRebuiltPlacementReportsARedelivery(): void
    {
        $replayed = $this->replayedOutcome ?? throw new RuntimeException('Nothing was replayed.');
        $first = Iter\last($this->firstOutcomes) ?? throw new RuntimeException('No refund.');

        if (!$replayed->isRedelivery()) {
            throw new RuntimeException('The rebuilt placement recorded the refund a second time.');
        }

        if (
            !$replayed->split->owedOnward->isEqualTo($first->split->owedOnward)
            || !$replayed->split->commission->isEqualTo($first->split->commission)
            || !$replayed->split->taxFor('VAT')->isEqualTo($first->split->taxFor('VAT'))
        ) {
            throw new RuntimeException('The rebuilt placement gave a different split from the one it first recorded.');
        }
    }

    #[Given('the platform pays seller :seller :amount GBP on :date')]
    public function thePlatformPaysTheSeller(string $seller, string $amount, string $date): void
    {
        $this->post(RemittanceTransactionFactory::forPrincipal(
            $this->nextTransactionId(),
            Provider::fromString($seller),
            Money::of($amount, 'GBP'),
            "PAY-{$seller}",
            self::at($date),
        ));
    }

    /**
     * The scheme takes the buyer's payment back, and the consumer puts part of the loss
     * on the seller. The core has no way to accept that allocation yet, so the step first
     * asks the order's placement to give the seller's share back, which a chargeback
     * cannot do, then posts the chargeback the only way the core has.
     */
    #[When(
        "the buyer's card payment for order :order is charged back for :amount GBP, and the platform's seller terms put :share GBP of it on the seller",
    )]
    public function theBuyersPaymentIsChargedBack(string $order, string $amount, string $share): void
    {
        if (Money::of($share, 'GBP')->isGreaterThan(Money::of($amount, 'GBP'))) {
            throw new RuntimeException('The seller cannot bear more than the chargeback.');
        }

        $chargeback = new Transaction(
            $this->nextTransactionId(),
            new Chargeback(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString(self::PROVIDER), 'dispute', "dp_{$order}"),
            new Provenance(ProvenanceType::Payment, "payment-{$order}"),
            self::at('2027-03-01'),
        );

        try {
            $this->requirePlacements()->retrieve(self::placementId($order))->reverse($chargeback);
        } catch (InvalidArgumentException $refusal) {
            $this->refusal = $refusal;
        }

        $this->post($chargeback);
    }

    #[Then("each seller's share of order :order is kept separately")]
    public function eachSellerHasItsOwnPlacement(string $order): void
    {
        $displaced = $this->displacedSellers[$order] ?? [];

        if ($displaced !== []) {
            $placed = $this->placedSellers[$order] ?? 'another seller';

            throw new RuntimeException(Str\format(
                'Order %s has one placement stream (%s), already booked for %s; %s had nowhere to book its share.',
                $order,
                self::placementId($order)->toString(),
                $placed,
                Str\join($displaced, ', '),
            ));
        }
    }

    // --- Business invoicing --------------------------------------------------

    #[Given('invoice :invoice is for :amount GBP')]
    public function aBusinessInvoiceIsOpen(string $invoice, string $amount): void
    {
        $this->invoices[$invoice] = Allocation::open(
            AllocationId::fromString("alloc-{$invoice}"),
            OrderId::fromString($invoice),
            Money::of($amount, 'GBP'),
        );
    }

    /**
     * Records the capture, then allocates part of it. The capture is kept so each
     * later allocation from the payment can pass it as the payment's capacity.
     */
    #[When('payment :payment takes :captured GBP from the customer and puts :amount GBP towards invoice :invoice')]
    public function aPaymentIsCapturedAndPays(string $payment, string $captured, string $amount, string $invoice): void
    {
        $this->captured[$payment] = Money::of($captured, 'GBP');
        $this->paymentPays($payment, $amount, $invoice);
    }

    /**
     * Allocates part of a captured payment to one invoice, as the consumer must
     * when a payment names no order. The payment's capacity is its capture less
     * everything it has offered so far, overpaid excess included; a payment whose
     * capture was never stated is offered whole.
     */
    #[When('payment :payment puts :amount GBP towards invoice :invoice')]
    public function paymentPays(string $payment, string $amount, string $invoice): void
    {
        $offered = Money::of($amount, 'GBP');
        $captured = $this->captured[$payment] ?? null;
        $capacity = $captured === null
            ? FundingCapacity::exactly($offered)
            : new FundingCapacity($captured, $this->funded[$payment] ?? Money::zero('GBP'));

        $this->invoice($invoice)->allocate(FundingSourceRef::capturedPayment($payment), $offered, $capacity);

        $this->funded[$payment] = ($this->funded[$payment] ?? Money::zero('GBP'))->plus($offered);
    }

    /**
     * Allocates part of a captured payment to one invoice and keeps a refusal,
     * so a scenario can assert that the core refused it.
     */
    #[When('payment :payment tries to put :amount GBP towards invoice :invoice')]
    public function paymentTriesToPay(string $payment, string $amount, string $invoice): void
    {
        $captured = $this->captured[$payment] ?? throw new RuntimeException("Payment {$payment} was never captured.");
        $funded = $this->funded[$payment] ?? Money::zero('GBP');
        $this->beyondCapture["{$payment}>{$invoice}"] = $funded
            ->plus(Money::of($amount, 'GBP'))
            ->isGreaterThan($captured);

        try {
            $this->paymentPays($payment, $amount, $invoice);
        } catch (DomainException $refusal) {
            $this->allocationRefusals["{$payment}>{$invoice}"] = $refusal->getMessage();
        }
    }

    #[Then(':amount GBP of invoice :invoice is still unpaid')]
    public function theInvoiceHasOutstanding(string $amount, string $invoice): void
    {
        $remaining = $this->invoice($invoice)->remaining();

        if (!$remaining->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException(
                "Expected invoice {$invoice} to have GBP {$amount} outstanding, not {$remaining}.",
            );
        }
    }

    #[Then('invoice :invoice is paid in full')]
    public function theInvoiceIsPaidInFull(string $invoice): void
    {
        $this->theInvoiceHasOutstanding('0.00', $invoice);
    }

    #[Then(':amount GBP was overpaid on invoice :invoice')]
    public function theInvoiceReportsOverpaid(string $amount, string $invoice): void
    {
        $excess = $this->invoice($invoice)->overpaymentExcess();

        if (!$excess->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected invoice {$invoice} to report GBP {$amount} overpaid, not {$excess}.");
        }
    }

    #[Then('putting payment :payment towards invoice :invoice is refused')]
    public function theAllocationIsRefused(string $payment, string $invoice): void
    {
        if (!($this->beyondCapture["{$payment}>{$invoice}"] ?? false)) {
            throw new RuntimeException(
                "Payment {$payment}'s capture covers the allocation to {$invoice}, so there is nothing to refuse.",
            );
        }

        if (!Iter\contains_key($this->allocationRefusals, "{$payment}>{$invoice}")) {
            throw new RuntimeException(
                "Expected the allocation of {$payment} to {$invoice} to be refused, but it was accepted.",
            );
        }
    }

    #[Given("a merchant's ledger")]
    public function aBusinessLedgerOnTheMerchantChart(): void
    {
        $this->open(new DefaultChartOfAccounts());
    }

    /** The invoice's placement, posted by the production placement policy from its totals. */
    #[Given('the merchant invoices customer :customer :total GBP on invoice :invoice, including :vat GBP of VAT')]
    public function aTaxedInvoiceIsBooked(string $customer, string $total, string $invoice, string $vat): void
    {
        $vatAmount = Money::of($vat, 'GBP');
        $source = JournalSource::fromEvent("billing.order.placed:{$invoice}");
        $entry = new DefaultPlacementPolicy()
            ->postPlacement($source, self::at('2027-01-01'), new OrderTotals(Money::of($total, 'GBP'), [new TaxTotal(
                'VAT',
                $vatAmount,
            )]), $this->requireChart())
            ->expect('a taxed invoice posts an entry');

        $this->recordEntry($source, $entry);
    }

    /**
     * The consumer supplies the tax the write-off relieves. A write-off is the one
     * bad-debt fact the core has, and it cannot carry tax, so the relief has nowhere to go.
     */
    #[When('the merchant writes off invoice :invoice as a bad debt of :amount GBP, and claims back :vat GBP of VAT')]
    public function theInvoiceIsWrittenOff(string $invoice, string $amount, string $vat): void
    {
        if (Money::of($vat, 'GBP')->isGreaterThan(Money::of($amount, 'GBP'))) {
            throw new RuntimeException('The relief cannot exceed the debt written off.');
        }

        $this->post(
            new Transaction(
                $this->nextTransactionId(),
                new WriteOff(),
                Money::of($amount, 'GBP'),
                new ExternalRef(Provider::fromString('internal'), 'write_off', $invoice),
                new Provenance(ProvenanceType::Manual, $invoice),
                self::at('2027-08-01'),
            ),
        );
    }

    /** An interest invoice of its own, placed to a revenue category the chart already offers. */
    #[When('the customer is invoiced :amount GBP of interest for paying invoice :invoice late')]
    public function lateInterestIsInvoiced(string $amount, string $invoice): void
    {
        $chart = $this->requireChart();
        $source = JournalSource::fromEvent("billing.order.placed:interest-{$invoice}");
        $entry = PlacementEntry::of(
            $source,
            self::at('2027-03-01'),
            new OrderTotals(Money::of($amount, 'GBP'), []),
            $chart,
            $chart->revenueForCategory('late_payment_interest'),
        )->expect('an interest invoice posts an entry');

        $this->recordEntry($source, $entry);
    }

    // --- Billed in EUR, paid out in GBP --------------------------------------

    /**
     * The charge is recorded in EUR. The rate it was booked at has nowhere to live
     * in the core; the scenario's expectations are worked out from it.
     */
    #[Given('card charge :charge takes :amount EUR from the customer, at :rate GBP to the euro')]
    public function aEurChargeIsBooked(string $charge, string $amount, string $rate): void
    {
        $transaction = new Transaction(
            $this->nextTransactionId(),
            new Charge(),
            Money::of($amount, 'EUR'),
            self::chargeRef($charge),
            new Provenance(ProvenanceType::Payment, "payment-{$charge}"),
            self::at('2027-01-10'),
        );

        $this->post($transaction);
        $this->charges[$charge] = $transaction;
    }

    /**
     * The provider's GBP payout report for the charge, reconciled by the production
     * settlement aggregate, and every fact it records posted to the ledger.
     */
    #[When('the provider pays card charge :charge out as :paid GBP')]
    public function theProviderPaysTheChargeOutInGbp(string $charge, string $paid): void
    {
        $known = $this->charges[$charge] ?? throw new RuntimeException("Charge {$charge} was never booked.");
        $provider = Provider::fromString(self::PROVIDER);
        $payout = Money::of($paid, 'GBP');

        $this->settlement = Settlement::ingest(
            SettlementId::fromString("settle-{$charge}"),
            new SettlementReport(
                $provider,
                new ExternalRef($provider, 'payout', "po_{$charge}"),
                $payout,
                self::at('2027-01-12'),
                new SettlementLine(SettlementLineType::Charge, self::chargeRef($charge), $payout, Money::zero('GBP')),
            ),
            new SequentialIdGenerator(),
            ReconciliationFacts::of($known),
        );

        foreach ($this->settlement->recordedTransactions() as $fact) {
            $this->post($fact);
        }
    }

    #[Then('the payout matches card charge :charge with nothing to look into')]
    public function theSettlementLineIsMatched(string $charge): void
    {
        $settlement = $this->settlement ?? throw new RuntimeException('No payout report was ingested.');
        $matched = $settlement
            ->lineStatus(self::chargeRef($charge))
            ->isSomeAnd(static fn(SettlementLineStatus $status): bool => $status === SettlementLineStatus::Matched);

        if (!$matched || !$settlement->isReconciled()) {
            $kinds = Str\join(
                Vec\map($settlement->discrepancies(), static fn($discrepancy): string => $discrepancy->kind->value),
                ', ',
            );

            throw new RuntimeException(
                "Expected line {$charge} to match with no discrepancy, but the settlement raised: {$kinds}.",
            );
        }
    }

    #[When('the customer is refunded :amount EUR of card charge :charge')]
    public function theBuyerIsRefundedInEur(string $amount, string $charge): void
    {
        $known = $this->charges[$charge] ?? throw new RuntimeException("Charge {$charge} was never booked.");
        $refund = $this->requestRefund("refund-{$charge}", $known, Money::of($amount, 'EUR'));
        $refund->submitToGateway(new GatewayAck(self::refundRef("refund-{$charge}"), self::at('2027-01-20')));
        $refund->succeed($this->nextTransactionId(), self::at('2027-01-21'));

        $this->post($refund->producedTransaction()->expect('a succeeded refund yields its transaction'));
    }

    // --- Refund webhooks -----------------------------------------------------

    #[Given('the merchant asks the provider to refund :amount GBP of card charge :charge as refund :refund')]
    public function aRefundIsRequested(string $amount, string $charge, string $refund): void
    {
        $this->refusal = null;
        $captured = new Transaction(
            TransactionId::fromString("txn-{$charge}"),
            new Charge(),
            Money::of('100.00', 'GBP'),
            self::chargeRef($charge),
            new Provenance(ProvenanceType::Payment, "payment-{$charge}"),
            self::at('2027-01-10'),
        );

        $this->refunds[$refund] = $this->requestRefund($refund, $captured, Money::of($amount, 'GBP'));
    }

    #[Given('the provider accepts refund :refund')]
    public function theProviderAcknowledgesTheRefund(string $refund): void
    {
        $this->refund($refund)->submitToGateway(new GatewayAck(self::refundRef($refund), self::at('2027-01-20')));
    }

    /** The gateway took the instruction but the call timed out, so no acknowledgement is recorded. */
    #[Given('the provider times out before accepting refund :refund')]
    public function theProviderTimesOut(string $refund): void
    {
        $this->refund($refund);
    }

    #[Given("the provider's webhook saying refund :refund succeeded arrives")]
    public function theRefundSucceededWebhookArrives(string $refund): void
    {
        try {
            $this->refund($refund)->succeedFromGateway(
                self::refundRef($refund),
                $this->nextTransactionId(),
                self::at('2027-01-21'),
            );
        } catch (DomainException $refusal) {
            $this->refusal = $refusal;
        }
    }

    #[When("the provider's late reply accepting refund :refund arrives")]
    public function theLateAcknowledgementArrives(string $refund): void
    {
        $this->refund($refund)->submitToGateway(new GatewayAck(self::refundRef($refund), self::at('2027-01-22')));
    }

    #[Given('the merchant records refund :refund in its books')]
    public function theMerchantPostsTheRefund(string $refund): void
    {
        $this->post($this->refund($refund)->producedTransaction()->expect('a succeeded refund yields its transaction'));
    }

    /**
     * A provider's failure is a decline while the refund is pending, and a reversal
     * once it has succeeded: the translator reads which from the refund's state.
     */
    #[When("the provider's webhook saying refund :refund failed arrives")]
    public function theRefundFailedWebhookArrives(string $refund): void
    {
        $error = new GatewayError(
            Provider::fromString(self::PROVIDER),
            'card_closed',
            'The card the refund was sent to is closed.',
            false,
            None(),
        );

        $target = $this->refund($refund);

        try {
            if ($target->state() === RefundState::Succeeded) {
                $target->reverse($error, $this->nextTransactionId(), self::at('2027-01-25'));
            } else {
                $target->fail($error, self::at('2027-01-25'));
            }
        } catch (DomainException $refusal) {
            $this->refusal = $refusal;
        }
    }

    #[When('the merchant records the reversal of refund :refund in its books')]
    public function theMerchantPostsTheReversal(string $refund): void
    {
        $this->post($this->refund($refund)->reversalTransaction()->expect('a reversed refund yields its reversal'));
    }

    #[Then('refund :refund has succeeded')]
    public function theRefundHasSucceeded(string $refund): void
    {
        $this->assertRefundState($refund, RefundState::Succeeded);
    }

    #[Then('refund :refund has been reversed')]
    public function theRefundHasBeenReversed(string $refund): void
    {
        $this->assertRefundState($refund, RefundState::Reversed);
    }

    // --- Books ---------------------------------------------------------------

    // Each step below reads one account the way a person would say it. Money owed or
    // earned sits on the credit side, so those steps expect the account to net to the
    // amount negated; money owed to the business sits on the debit side.

    #[Then('the platform owes seller :seller :amount GBP')]
    public function thePlatformOwesTheSeller(string $seller, string $amount): void
    {
        $this->assertNet("principal_creditor:{$seller}", Money::of($amount, 'GBP')->negated());
    }

    #[Then('seller :seller owes the platform :amount GBP')]
    public function theSellerOwesThePlatform(string $seller, string $amount): void
    {
        $this->assertNet("principal_creditor:{$seller}", Money::of($amount, 'GBP'));
    }

    #[Then('the platform has earned :amount GBP commission from seller :seller')]
    public function thePlatformHasEarnedCommission(string $amount, string $seller): void
    {
        $this->assertNet("commission_income:{$seller}", Money::of($amount, 'GBP')->negated());
    }

    #[Then('the platform owes :amount GBP of VAT')]
    public function thePlatformOwesVat(string $amount): void
    {
        $this->assertNet('tax_liability:VAT', Money::of($amount, 'GBP')->negated());
    }

    #[Then('the platform is owed :amount GBP by the buyer')]
    public function thePlatformIsOwedByTheBuyer(string $amount): void
    {
        $this->assertNet('accounts_receivable', Money::of($amount, 'GBP'));
    }

    #[Then(":amount GBP has been paid out of the account holding sellers' money")]
    public function sellersMoneyHasBeenPaidOut(string $amount): void
    {
        $this->assertNet('held_money_bank:default', Money::of($amount, 'GBP')->negated());
    }

    #[Then(':amount GBP is booked as income to :account')]
    public function incomeIsBookedTo(string $amount, string $account): void
    {
        $this->assertNet($account, Money::of($amount, 'GBP')->negated());
    }

    #[Then('the merchant is owed :amount GBP for it')]
    public function theMerchantIsOwed(string $amount): void
    {
        $this->assertNet('accounts_receivable', Money::of($amount, 'GBP'));
    }

    #[Then('the merchant no longer owes any VAT')]
    public function theMerchantOwesNoVat(): void
    {
        $this->assertNet('tax_liability:VAT', Money::zero('GBP'));
    }

    #[Then('the merchant has lost :amount GBP to bad debt')]
    public function theMerchantHasLostToBadDebt(string $amount): void
    {
        $this->assertNet('bad_debt', Money::of($amount, 'GBP'));
    }

    #[Then("the merchant's refunds come to :amount :currency")]
    public function theMerchantsRefundsComeTo(string $amount, string $currency): void
    {
        $this->assertNet('refunds', Money::of($amount, $currency));
    }

    /** Money the provider has collected for the merchant and not yet paid out. */
    #[Then('the provider holds :amount :currency for the merchant')]
    public function theProviderHolds(string $amount, string $currency): void
    {
        $this->assertNet('gateway_clearing:' . self::PROVIDER, Money::of($amount, $currency));
    }

    /** A gain is income, so it sits on the credit side; a loss is a cost on the debit side. */
    #[Then('the difference of :amount GBP is booked to :account as a :result')]
    public function theDifferenceIsBookedAs(string $amount, string $account, string $result): void
    {
        $difference = Money::of($amount, 'GBP');

        $this->assertNet($account, match ($result) {
            'gain' => $difference->negated(),
            'loss' => $difference,
            default => throw new RuntimeException("An exchange difference is a gain or a loss, not {$result}."),
        });
    }

    /** Debits minus credits on one account, in one currency, across every entry posted. */
    private function assertNet(string $account, Money $expected): void
    {
        $net = $this->net($account, $expected->getCurrency()->getCurrencyCode());

        if (!$net->isEqualTo($expected)) {
            throw new RuntimeException("Expected {$account} to net to {$expected}, but it nets to {$net}.");
        }
    }

    private function net(string $account, string $currency): Money
    {
        $messages = $this->ledgerMessages ?? throw new RuntimeException('The scenario has no ledger.');
        $net = Money::zero($currency);

        foreach ($messages->retrieveAll(self::ledgerId()) as $message) {
            $event = $message->payload();

            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            foreach ($event->entry->lines as $line) {
                if (
                    $line->account->code !== $account
                    || $line->amount->getCurrency()->getCurrencyCode() !== $currency
                ) {
                    continue;
                }

                $net = $line->isDebit() ? $net->plus($line->amount) : $net->minus($line->amount);
            }
        }

        return $net;
    }

    private function open(ChartOfAccounts $chart): void
    {
        $inflector = BillingClassNames::inflector();
        $this->ledgerMessages = new InMemoryMessageRepository();
        $this->ledgers = new EventSourcedAggregateRootRepository(
            Ledger::class,
            $this->ledgerMessages,
            classNameInflector: $inflector,
        );
        $this->placementMessages = new InMemoryMessageRepository();
        $this->placements = new EventSourcedAggregateRootRepository(
            AgencyPlacement::class,
            $this->placementMessages,
            classNameInflector: $inflector,
        );
        $this->chart = $chart;
        $this->sequence = 0;

        $this->ledgers->persist(Ledger::open(self::ledgerId()));
    }

    private function requestRefund(string $refund, Transaction $charge, Money $amount): Refund
    {
        return Refund::request(
            new RequestRefund(
                RefundId::fromString($refund),
                RefundedCharge::of(
                    PaymentId::fromString("payment-{$charge->externalRef->id}"),
                    $charge->id,
                    $charge->externalRef,
                ),
                $amount,
                RefundReason::CustomerRequest,
                new ChargeRefundability($charge->money, Money::zero($charge->money->getCurrency())),
                RefundRoute::toGateway(),
            ),
        )->expect('the refund is within what was captured');
    }

    private function assertRefundState(string $refund, RefundState $expected): void
    {
        $state = $this->refund($refund)->state();

        if ($state !== $expected) {
            $because = $this->refusal === null
                ? ''
                : " The provider's report was refused: {$this->refusal->getMessage()}";

            throw new RuntimeException(
                "Expected refund {$refund} to be {$expected->value}, but it is {$state->value}.{$because}",
            );
        }
    }

    private function post(Transaction $transaction): void
    {
        $ledger = $this->retrieveLedger();
        $ledger
            ->recordTransaction($transaction, new DefaultPostingPolicy()->post($transaction, $this->requireChart()))
            ->expect('no accounting period is closed in these scenarios');
        $this->requireLedgers()->persist($ledger);
    }

    private function recordEntry(JournalSource $source, JournalEntry $entry): void
    {
        $ledger = $this->retrieveLedger();
        $ledger->recordEntry($source, $entry)->expect('no accounting period is closed in these scenarios');
        $this->requireLedgers()->persist($ledger);
    }

    private static function at(string $date): Instant
    {
        return LocalDate::parse($date)->atTime(LocalTime::midnight())->atTimeZone(TimeZone::utc())->getInstant();
    }

    private static function ledgerId(): LedgerId
    {
        return LedgerId::fromString('marketplace-ledger');
    }

    private static function placementId(string $order): AgencyPlacementId
    {
        return AgencyPlacementId::forOrder(OrderId::fromString($order));
    }

    private static function chargeRef(string $charge): ExternalRef
    {
        return new ExternalRef(Provider::fromString(self::PROVIDER), 'charge', $charge);
    }

    private static function refundRef(string $refund): ExternalRef
    {
        return new ExternalRef(Provider::fromString(self::PROVIDER), 'refund', "re_{$refund}");
    }

    private function nextTransactionId(): TransactionId
    {
        $this->sequence++;

        return TransactionId::fromString('txn-' . $this->sequence);
    }

    private function invoice(string $invoice): Allocation
    {
        return $this->invoices[$invoice] ?? throw new RuntimeException("Invoice {$invoice} was never opened.");
    }

    private function refund(string $refund): Refund
    {
        return $this->refunds[$refund] ?? throw new RuntimeException("Refund {$refund} was never requested.");
    }

    private function retrieveLedger(): Ledger
    {
        return $this->requireLedgers()->retrieve(self::ledgerId());
    }

    /** @return EventSourcedAggregateRootRepository<Ledger> */
    private function requireLedgers(): EventSourcedAggregateRootRepository
    {
        return $this->ledgers ?? throw new RuntimeException('The scenario has no ledger.');
    }

    /** @return EventSourcedAggregateRootRepository<AgencyPlacement> */
    private function requirePlacements(): EventSourcedAggregateRootRepository
    {
        return $this->placements ?? throw new RuntimeException('The scenario has no marketplace.');
    }

    private function requireChart(): ChartOfAccounts
    {
        return $this->chart ?? throw new RuntimeException('The scenario has no ledger.');
    }

    private function requireAgencyChart(): AgencyChart
    {
        $chart = $this->requireChart();

        return $chart instanceof AgencyChart
            ? $chart
            : throw new RuntimeException('The marketplace needs the agency chart.');
    }
}
