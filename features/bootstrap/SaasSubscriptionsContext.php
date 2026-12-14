<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\DeferredRevenuePlacementPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Refunds\Refund;
use Psl\Collection\Vector;
use Psl\Math;
use Psl\Str;
use Superscript\Monads\Option\None;
use Superscript\Monads\Result\Result;

/**
 * Acceptance steps for a subscription business billing plans, seats, add-ons and
 * coupons as orders.
 *
 * The steps play the consumer's subscription system: they rate each change into
 * lines, keep the record of what each original line has had credited (the
 * position a credit line is bounded by), book placements and credits to the
 * ledger, and apply paid state from the allocation. Everything else is the
 * production code: the order and allocation aggregates, the credit-note policy,
 * the placement and posting policies, the real ledger stream, and the settlement
 * saga.
 */
final class SaasSubscriptionsContext implements Context
{
    private const string TAX = 'VAT';

    private const int PLACED_AT = 1_767_225_600;

    private const string OPEN_PERIOD = 'these books close no accounting period';

    private ?Order $document = null;

    private ?OrderId $documentId = null;

    private ?Order $invoice = null;

    private ?OrderId $invoiceId = null;

    private ?Allocation $allocation = null;

    /**
     * The consumer's projection of each charged line: where it was charged, what
     * it charged, and what has been credited against it since.
     *
     * @var array<string, array{order: OrderId, line: LineId, net: Money, tax: Money, creditedNet: Money, creditedTax: Money}>
     */
    private array $originals = [];

    /** @var array<string, list<object>> order id => every event it has released */
    private array $released = [];

    private ?Ledger $ledger = null;

    private ?CustomerBalance $balance = null;

    /** @var array<string, Result<string, RefundRejection>> */
    private array $refundOutcomes = [];

    /** @var list<JournalEntryPosted> */
    private array $posted = [];

    private ?PlacementPolicy $placementPolicy = null;

    private ?Throwable $refusal = null;

    private ?OrderLine $seatLine = null;

    private ?OrderSettlementProcess $settlement = null;

    private ?Instant $deadline = null;

    private int $sequence = 0;

    private int $lineSequence = 0;

    #[Given('a renewal invoice charged:')]
    public function aRenewalInvoiceCharged(TableNode $lines): void
    {
        $this->aRenewalInvoiceIsDrafted();

        foreach ($lines->getColumnsHash() as $row) {
            $this->itCharges((string) $row['line'], (string) $row['net'], (string) $row['vat']);
        }

        $this->itIsPlaced();
    }

    #[Given('the business starts a renewal invoice')]
    public function aRenewalInvoiceIsDrafted(): void
    {
        $this->draft(OrderOrigin::RecurringInvoice);
        $this->invoice = $this->document;
        $this->invoiceId = $this->documentId;
    }

    #[When('the customer changes plan halfway through the month')]
    #[When('the customer adds seats halfway through the month')]
    #[When('the customer changes plan again')]
    public function aPlanChangeIsDrafted(): void
    {
        $this->draft(OrderOrigin::Adjustment);
    }

    #[When('the customer cancels halfway through the month')]
    #[When('the customer cancels after three months')]
    public function aCancellationCreditNoteIsDrafted(): void
    {
        $this->draft(OrderOrigin::CreditNote);
    }

    #[When('it charges :line at :net GBP plus :tax GBP of VAT')]
    public function itCharges(string $line, string $net, string $tax): void
    {
        $taxed = Money::of($net, 'GBP')->plus(Money::of($tax, 'GBP'));

        $this->chargeLine(
            new OrderLine(
                $this->nextLineId(),
                new None(),
                $line,
                1,
                Money::of($net, 'GBP'),
                [],
                [self::exclusiveTax($tax)],
                $taxed,
            ),
        );
    }

    #[When('it charges :line at :net GBP with no VAT')]
    public function itChargesWithoutVat(string $line, string $net): void
    {
        $this->itCharges($line, $net, '0.00');
    }

    #[When('it charges :line at :gross GBP including :tax GBP of :code tax')]
    public function itChargesInclusive(string $line, string $gross, string $tax, string $code): void
    {
        $this->chargeLine(
            new OrderLine(
                $this->nextLineId(),
                new None(),
                $line,
                1,
                Money::of($gross, 'GBP'),
                [],
                [new TaxLine($code, $code, TaxTreatment::Inclusive, Money::of($tax, 'GBP'))],
                Money::of($gross, 'GBP'),
            ),
        );
    }

    #[When('it charges :quantity :line at :unit GBP each plus :tax GBP of VAT')]
    public function itChargesPerUnit(int $quantity, string $line, string $unit, string $tax): void
    {
        $this->chargeLine(
            new OrderLine(
                $this->nextLineId(),
                new None(),
                $line,
                $quantity,
                Money::of($unit, 'GBP'),
                [],
                [self::exclusiveTax($tax)],
                Money::of($unit, 'GBP')->multipliedBy($quantity)->plus(Money::of($tax, 'GBP')),
            ),
        );
    }

    #[When('it charges :line at :gross GBP with a :percent percent coupon, plus :tax GBP of VAT')]
    public function itChargesWithACoupon(string $line, string $gross, string $percent, string $tax): void
    {
        $discount = Money::of($gross, 'GBP')->multipliedBy($percent)->dividedBy(100);

        $this->chargeLine(
            new OrderLine(
                $this->nextLineId(),
                new None(),
                $line,
                1,
                Money::of($gross, 'GBP'),
                [new DiscountSnapshot(new None(), "{$percent}% off", DiscountKind::Percentage, $discount)],
                [self::exclusiveTax($tax)],
                Money::of($gross, 'GBP')->minus($discount)->plus(Money::of($tax, 'GBP')),
            ),
        );
    }

    /**
     * The step the subscription system would like to take: keep the seat count and
     * the full-period seat price on the line, with the total prorated and rounded
     * once. Any refusal is kept for the assertion.
     */
    #[When('it charges :quantity :line at :unit GBP each for :days of :period days, :total GBP in all')]
    public function itChargesProratedSeats(int $quantity, string $line, string $unit, string $total): void
    {
        try {
            $this->seatLine = new OrderLine(
                $this->nextLineId(),
                new None(),
                $line,
                $quantity,
                Money::of($unit, 'GBP'),
                [],
                [],
                Money::of($total, 'GBP'),
            );
            $this->requireDocument()->addLine($this->seatLine);
        } catch (Throwable $refusal) {
            $this->refusal = $refusal;
        }
    }

    #[When('a :amount GBP discount labelled :label is applied to it')]
    public function aDiscountCodeIsApplied(string $amount, string $label): void
    {
        $this->requireDocument()->applyDiscount(
            new DiscountSnapshot(new None(), $label, DiscountKind::Fixed, Money::of($amount, 'GBP')),
        );
    }

    #[When('it credits :net GBP for the unused :line time')]
    public function itCredits(string $net, string $line): void
    {
        $original = $this->originals[$line] ?? throw new RuntimeException("No line {$line} was charged.");
        $position = $this->positionOf($line);
        $amount = Money::of($net, 'GBP');

        // The tax is the business's to work out; this one credits at the rate it charged.
        $taxes = $position->taxFor($amount);

        $this->requireDocument()->creditLine($this->nextLineId(), $position, $amount, $taxes, "Unused {$line}");

        $this->originals[$line]['creditedNet'] = $original['creditedNet']->plus($amount);
        $this->originals[$line]['creditedTax'] = $original['creditedTax']->plus($taxes[0]->amount);
    }

    #[Then('crediting :net GBP for the unused :line time is refused')]
    public function creditingIsRefused(string $net, string $line): void
    {
        try {
            $this->itCredits($net, $line);
        } catch (DomainException $refusal) {
            if (!Str\contains($refusal->getMessage(), 'still creditable')) {
                throw new RuntimeException("Refused for another reason: {$refusal->getMessage()}");
            }

            return;
        }

        throw new RuntimeException("Crediting GBP {$net} of {$line} was accepted.");
    }

    #[Given('an earlier plan change credited :net GBP for the unused :line time')]
    public function aPlanChangeCredited(string $net, string $line): void
    {
        $this->aPlanChangeIsDrafted();
        $this->itCredits($net, $line);
        $this->itIsPlaced();
    }

    /**
     * Places the document and, as the consumer's issuer does, opens an allocation for
     * anything it leaves due.
     */
    #[When('it is issued')]
    public function itIsPlaced(): void
    {
        $document = $this->requireDocument();
        $document->place(Instant::of(self::PLACED_AT));
        $this->release();

        $due = $document->amountDue()->expect('a placed order has an amount due');

        if ($due->isPositive() && $document === $this->invoice) {
            $this->allocation = Allocation::open(
                AllocationId::fromString('alc-' . $this->requireDocumentId()->value),
                $this->requireDocumentId(),
                $due,
            );
        }
    }

    /** A refusal is an acceptable answer here, so it is kept rather than thrown. */
    #[When('the business tries to issue it')]
    public function itIsPlacedOrRefused(): void
    {
        try {
            $this->itIsPlaced();
        } catch (DomainException $refusal) {
            $this->refusal = $refusal;
        }
    }

    /**
     * The consumer's split, each part carried out by hand: the card part as a
     * gateway refund, the store-credit part by reversing the balance application
     * and its allocation. No saga coordinates the two.
     */
    #[When('the business refunds :card GBP to the card and :credit GBP to the store credit')]
    public function theConsumerRefundsEachPart(string $card, string $credit): void
    {
        $charge = RefundedCharge::of(
            PaymentId::fromString('pay-card-1'),
            TransactionId::fromString('txn-card-1'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_card_1'),
        );
        $captured = Money::of($card, 'GBP');

        $this->refundOutcomes = [
            'card' => Refund::request(
                new RequestRefund(
                    RefundId::fromString('refund-card'),
                    $charge,
                    Money::of($card, 'GBP'),
                    RefundReason::CustomerRequest,
                    new ChargeRefundability($captured, Money::zero('GBP')),
                    RefundRoute::toGateway(),
                ),
            )->map(static fn(): string => 'accepted'),
        ];

        $orderId = $this->requireDocumentId();
        $this->requireBalance()->reverseApplication($orderId, Money::of($credit, 'GBP'));
        ($this->allocation ?? throw new RuntimeException('The invoice has no allocation.'))->reverse(
            FundingSourceRef::balanceApplication('cbal-customer-1'),
            ObligationRef::forOrder($orderId),
            Money::of($credit, 'GBP'),
        );
    }

    #[Then('the card refund is accepted')]
    public function theCardPartIsAccepted(): void
    {
        $outcome = $this->refundOutcomes['card'] ?? throw new RuntimeException('No card refund was raised.');

        $outcome->inspectErr(static function (RefundRejection $rejection): void {
            throw new RuntimeException("The card part of the refund was refused: {$rejection->message}");
        });
    }

    #[Then('the invoice has had :amount GBP paid towards it')]
    public function theInvoiceHasAllocated(string $amount): void
    {
        $allocated = ($this->allocation ?? throw new RuntimeException(
            'The invoice has no allocation.',
        ))->totalAllocated();

        if (!$allocated->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected the invoice to have GBP {$amount} allocated, it has {$allocated}.");
        }
    }

    #[Then('the customer owes :amount GBP on it')]
    public function theDocumentIsDue(string $amount): void
    {
        $due = $this->requireDocument()->amountDue()->expect('a placed order has an amount due');

        if (!$due->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected GBP {$amount} due, got {$due}.");
        }
    }

    #[Then('that includes :amount GBP of VAT')]
    public function thePlacementCarriesVat(string $amount): void
    {
        $tax = $this->placedTaxFor(self::TAX);

        if (!$tax->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected the placement to carry GBP {$amount} of VAT, got {$tax}.");
        }
    }

    #[Then('the customer is owed :amount GBP of credit, including :tax GBP of VAT')]
    public function theDocumentRaisesCredit(string $amount, string $tax): void
    {
        $credit = $this->requireDocument()->netCredit()->expect('The document netted below zero.');

        if (!$credit->amountDue->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected GBP {$amount} of customer credit, got {$credit->amountDue}.");
        }

        $carried = Money::zero('GBP');

        foreach ($credit->taxes as $total) {
            if ($total->code === self::TAX) {
                $carried = $carried->plus($total->amount);
            }
        }

        if (!$carried->isEqualTo(Money::of($tax, 'GBP'))) {
            throw new RuntimeException("Expected the credit to carry GBP {$tax} of VAT, got {$carried}.");
        }
    }

    #[Then('the customer is owed :amount GBP of credit, with no VAT')]
    public function theDocumentRaisesCreditWithoutVat(string $amount): void
    {
        $this->theDocumentRaisesCredit($amount, '0.00');
    }

    #[Then('issuing it is refused because the discount is bigger than its charges')]
    public function placingIsRefusedForAnOversizedDiscount(): void
    {
        $refusal = $this->refusal ?? throw new RuntimeException('Placing the document was not refused.');

        if (!Str\contains($refusal->getMessage(), 'never customer credit')) {
            throw new RuntimeException("Placing was refused for another reason: {$refusal->getMessage()}");
        }
    }

    #[Then('the discount gives the customer no credit')]
    public function theDiscountCodeRaisesNoCredit(): void
    {
        $this
            ->requireDocument()
            ->netCredit()
            ->inspect(static function (OrderTotals $credit): void {
                throw new RuntimeException(
                    "The discount was turned into GBP {$credit->amountDue->getAmount()} of customer credit.",
                );
            });
    }

    /**
     * Store credit on the customer's balance, which is how the consumer holds a gift
     * card. Credited as value the customer prepaid; naming no top-up charge, it can
     * be spent but not withdrawn.
     */
    #[Given("the customer's balance holds :amount GBP of store credit")]
    public function theBalanceHoldsStoreCredit(string $amount): void
    {
        $this->balance = CustomerBalance::open(CustomerBalanceId::fromString('cbal-customer-1'));
        $this->balance->credit(Money::of($amount, 'GBP'), CreditOrigin::of(CreditSource::Prepayment));
    }

    #[When('the store credit pays what the invoice owes')]
    public function theStoreCreditPays(): void
    {
        $balance = $this->requireBalance();
        $allocation = $this->allocation ?? throw new RuntimeException('The invoice has no allocation.');
        $order = $this->requireDocument();
        $due = $order->amountDue()->expect('a placed order has an amount due');
        $spend = Money::min($due, $balance->internalAvailableIn($due->getCurrency()));

        $applied = $balance
            ->applyToOrder($this->requireDocumentId(), $spend, 'gift-card')
            ->expect('the gift card covers what is applied');
        $allocation->allocate(
            FundingSourceRef::balanceApplication('cbal-customer-1'),
            $applied,
            FundingCapacity::exactly($applied),
        );

        $allocated = $allocation->totalAllocated();
        $allocated->isLessThan($due) ? $order->markPartiallyPaid($allocated) : $order->markPaid($allocated);
    }

    #[Given('it is paid :card GBP by card and :credit GBP by store credit')]
    public function itIsPaidByCardAndStoreCredit(string $card, string $credit): void
    {
        $allocation = $this->allocation ?? throw new RuntimeException('The invoice has no allocation.');
        $order = $this->requireDocument();

        $allocation->allocate(
            FundingSourceRef::capturedPayment('pay-card-1'),
            Money::of($card, 'GBP'),
            FundingCapacity::exactly(Money::of($card, 'GBP')),
        );

        $applied = $this
            ->requireBalance()
            ->applyToOrder($this->requireDocumentId(), Money::of($credit, 'GBP'), 'store-credit')
            ->expect('the store credit covers its share');
        $allocation->allocate(
            FundingSourceRef::balanceApplication('cbal-customer-1'),
            $applied,
            FundingCapacity::exactly($applied),
        );

        $order->markPaid($allocation->totalAllocated());
    }

    #[Then("the customer's balance still holds :amount GBP")]
    public function theBalanceStillHolds(string $amount): void
    {
        $held = $this->requireBalance()->internalAvailableIn(Currency::of('GBP'));

        if (!$held->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected the balance to hold GBP {$amount}, it holds {$held}.");
        }
    }

    #[Then('spending :amount GBP more of the store credit is refused')]
    public function spendingMoreIsRefused(string $amount): void
    {
        $this
            ->requireBalance()
            ->applyToOrder(OrderId::fromString('next-purchase'), Money::of($amount, 'GBP'), 'gift-card-2')
            ->inspect(static function (Money $applied): void {
                throw new RuntimeException("GBP {$applied->getAmount()} was applied beyond the store credit.");
            });
    }

    #[Given('the business recognises subscription revenue over the term')]
    public function theBooksDeferRevenue(): void
    {
        $this->openBooks(new DeferredRevenuePlacementPolicy());
    }

    #[Given('the business recognises subscription revenue when it invoices')]
    public function theBooksRecogniseRevenueAtTheInvoice(): void
    {
        $this->openBooks(new DefaultPlacementPolicy());
    }

    #[Given('the invoice is booked')]
    public function theInvoiceIsBooked(): void
    {
        $invoice = $this->requireInvoiceId();
        $policy = $this->placementPolicy ?? throw new RuntimeException('The scenario has no books.');
        $placed = $this->placementOf($invoice);
        $source = JournalSource::fromEvent("billing.order.placed:{$invoice->value}");

        $policy
            ->postPlacement($source, $placed->placedAt, $placed->totals, new DefaultChartOfAccounts())
            ->inspect(function (JournalEntry $entry) use ($source): void {
                $this->requireLedger()->recordEntry($source, $entry)->expect(self::OPEN_PERIOD);
            });
        $this->drainLedger();
    }

    #[Given(':amount GBP of it has been recognised as revenue')]
    public function revenueHasBeenRecognised(string $amount): void
    {
        $chart = new DefaultChartOfAccounts();
        $source = JournalSource::fromEvent('revenue.recognised:' . $this->requireInvoiceId()->value);

        $this
            ->requireLedger()
            ->recordEntry($source, JournalEntry::of($source, Instant::of(self::PLACED_AT + 1), new Vector([
                JournalLine::debit($chart->deferredRevenue(), Money::of($amount, 'GBP')),
                JournalLine::credit($chart->revenue(), Money::of($amount, 'GBP')),
            ])))
            ->expect(self::OPEN_PERIOD);
        $this->drainLedger();
    }

    /** What the consumer does with billing.order.netted_to_credit, following the ledger guide. */
    #[When("its credit is added to the customer's balance")]
    public function itsCreditIsPosted(): void
    {
        $netted = null;

        foreach ($this->released[$this->requireDocumentId()->value] ?? [] as $event) {
            if ($event instanceof OrderNettedToCredit) {
                $netted = $event;
            }
        }

        if (!$netted instanceof OrderNettedToCredit) {
            throw new RuntimeException('The document raised no customer credit.');
        }

        $transaction = CreditNoteTransactionFactory::forNettedCredit(
            $netted,
            CustomerBalanceId::fromString('cbal-customer-1'),
            new ExternalRef(Provider::fromString('internal'), 'credit_note', $this->requireDocumentId()->value),
            TransactionId::fromString('txn-' . $this->requireDocumentId()->value),
            Instant::of(self::PLACED_AT + 2),
        );

        $this->balance?->credit($netted->credit->amountDue, CreditOrigin::of(CreditSource::CreditNote));

        $this
            ->requireLedger()
            ->recordTransaction($transaction, new DefaultPostingPolicy()->post(
                $transaction,
                new DefaultChartOfAccounts(),
            ))
            ->expect(self::OPEN_PERIOD);
        $this->drainLedger();
    }

    #[Then('the books show :amount GBP of deferred revenue')]
    public function theBooksShowDeferredRevenue(string $amount): void
    {
        $this->assertBooks('deferred_revenue', self::credited($amount));
    }

    #[Then('the books show :amount GBP of VAT owed')]
    public function theBooksShowVatOwed(string $amount): void
    {
        $this->assertBooks('tax_liability:' . self::TAX, self::credited($amount));
    }

    #[Then('the books show :amount GBP of revenue')]
    public function theBooksShowRevenue(string $amount): void
    {
        $this->assertBooks('revenue', self::credited($amount));
    }

    #[Then('the books show :amount GBP of credit notes')]
    public function theBooksShowCreditNotes(string $amount): void
    {
        $this->assertBooks('credit_notes', Money::of($amount, 'GBP'));
    }

    #[Then('the books show the customer owing :amount GBP')]
    public function theBooksShowTheCustomerOwing(string $amount): void
    {
        $this->assertBooks('accounts_receivable', Money::of($amount, 'GBP'));
    }

    #[Then('the books show :amount GBP of credit held for the customer')]
    public function theBooksShowCreditHeldForTheCustomer(string $amount): void
    {
        $this->assertBooks('customer_balance:internal', self::credited($amount));
    }

    #[Given('dunning gives up and the invoice expires')]
    public function dunningGivesUp(): void
    {
        $this->requireDocument()->expire(Instant::of(self::PLACED_AT)->plus(Duration::ofDays(21)));
        $this->release();
    }

    /**
     * The late capture is allocated and the consumer decides to reinstate the expired
     * invoice. The core has no reinstatement, so the nearest the consumer's paid-state
     * handler can do is mark the order paid, as the ordering guide describes. A refusal
     * from the order is kept for the assertion.
     */
    #[When('the customer pays :amount GBP towards the invoice and the business reinstates it')]
    public function theCustomerPaysLate(string $amount): void
    {
        $allocation = $this->allocation ?? throw new RuntimeException('The invoice has no allocation.');
        $allocation->allocate(
            FundingSourceRef::capturedPayment('pay-late'),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );

        $order = $this->requireDocument();
        $allocated = $allocation->totalAllocated();
        $due = $order->amountDue()->expect('an allocated order has been placed');

        try {
            $allocated->isLessThan($due) ? $order->markPartiallyPaid($allocated) : $order->markPaid($allocated);
        } catch (DomainException $refusal) {
            $this->refusal = $refusal;
        }
    }

    #[Then('the invoice is paid')]
    public function theInvoiceIsPaid(): void
    {
        $state = $this->requireDocument()->state();

        if ($state !== OrderState::Paid) {
            throw new RuntimeException(
                "Expected the invoice to be paid, but it is {$state->value}"
                . ($this->refusal === null ? '.' : ": {$this->refusal->getMessage()}"),
            );
        }
    }

    #[Given('orders are given :days day to pay by default')]
    public function orderSettlementGivesEveryOrder(int $days): void
    {
        $this->settlement = new OrderSettlementProcess(Duration::ofDays($days));
    }

    /**
     * The terms have nowhere to go: neither the order nor `billing.order.placed` carries
     * them, and the saga was built before the order existed.
     */
    #[When('a renewal invoice of :amount GBP payable within :days days is issued')]
    public function aRenewalInvoiceWithTermsIsPlaced(string $amount, int $days): void
    {
        $settlement = $this->settlement ?? throw new RuntimeException('The scenario has no settlement saga.');
        $order = OrderId::fromString('invoice-terms');
        $placedAt = Instant::of(self::PLACED_AT);

        $message = new Message(new OrderPlaced(new OrderTotals(Money::of($amount, 'GBP'), []), $placedAt), [
            MessageHeaders::TENANT_ID => TenantId::single()->toString(),
            MessageHeaders::CORRELATION_ID => 'subscription-1',
            Header::EVENT_ID => 'evt-placed',
            Header::AGGREGATE_ROOT_ID => $order,
        ])->withTimeOfRecording(Instants::toNative($placedAt));

        $facts = $settlement->requires($message)->mapOrElse(
            static fn(): ProcessFacts => ProcessFacts::none(),
            static fn(FactRequest $request): ProcessFacts => ProcessFacts::forBalances(
                $request,
                new AvailableBalance($order, CustomerBalanceId::fromString('cbal-customer-1'), Money::zero('GBP')),
            ),
        );

        $settlement->handle(
            new ProcessInput(
                MessageCorrelation::keyFor(OrderSettlementProcess::type(), $message)->withScope($order->value),
                $message,
                $facts,
            ),
        );

        foreach ($settlement->reaction()->deadlines() as $instruction) {
            if ($instruction instanceof ScheduleDeadline) {
                $this->deadline = $instruction->at;
            }
        }
    }

    #[Then('the invoice must be paid within :days days of being issued')]
    public function theInvoiceMustBePaidWithin(int $days): void
    {
        $deadline = $this->deadline ?? throw new RuntimeException('The saga armed no payment deadline.');
        $expected = Instant::of(self::PLACED_AT)->plus(Duration::ofDays($days));

        if (!$deadline->isEqualTo($expected)) {
            $armed = Math\div($deadline->getEpochSecond() - self::PLACED_AT, 86_400);

            throw new RuntimeException(
                "Expected a deadline {$days} days after the invoice was issued, but the saga armed {$armed}.",
            );
        }
    }

    #[Then('the seat line keeps :quantity seats and totals :total GBP')]
    public function theSeatLineKeepsItsSeats(int $quantity, string $total): void
    {
        if ($this->refusal !== null) {
            throw new RuntimeException("The seat line was refused: {$this->refusal->getMessage()}");
        }

        $line = $this->seatLine ?? throw new RuntimeException('No seat line was charged.');

        if ($line->quantity !== $quantity || !$line->lineTotal->isEqualTo(Money::of($total, 'GBP'))) {
            throw new RuntimeException("Expected {$quantity} seats totalling GBP {$total}.");
        }
    }

    private function draft(OrderOrigin $origin): void
    {
        $this->sequence++;
        $this->documentId = OrderId::fromString("document-{$this->sequence}");
        $this->document = Order::draft(
            new DraftOrder($this->documentId, CustomerId::fromString('customer-1'), $origin, Currency::of('GBP')),
        );
        $this->refusal = null;
        $this->release();
    }

    private function chargeLine(OrderLine $line): void
    {
        $this->requireDocument()->addLine($line);

        if ($this->document !== $this->invoice) {
            return;
        }

        $this->originals[$line->description] = [
            'order' => $this->requireDocumentId(),
            'line' => $line->lineId,
            'net' => $line->netOfTax(),
            'tax' => $line->taxTotal(),
            'creditedNet' => Money::zero('GBP'),
            'creditedTax' => Money::zero('GBP'),
        ];
    }

    private function positionOf(string $line): CreditableLine
    {
        $original = $this->originals[$line] ?? throw new RuntimeException("No line {$line} was charged.");

        return new CreditableLine(
            new CreditedLine($original['order'], $original['line'], Instant::of(self::PLACED_AT)),
            $original['net'],
            $original['creditedNet'],
            [new CreditableTax(self::TAX, $original['tax'], $original['creditedTax'])],
        );
    }

    private function placedTaxFor(string $code): Money
    {
        $owed = Money::zero('GBP');

        foreach ($this->placementOf($this->requireDocumentId())->totals->taxes as $total) {
            if ($total->code === $code) {
                $owed = $owed->plus($total->amount);
            }
        }

        return $owed;
    }

    private function placementOf(OrderId $order): OrderPlaced
    {
        foreach ($this->released[$order->value] ?? [] as $event) {
            if ($event instanceof OrderPlaced) {
                return $event;
            }
        }

        throw new RuntimeException("Order {$order->value} was not placed.");
    }

    private function release(): void
    {
        $id = $this->requireDocumentId()->value;

        foreach ($this->requireDocument()->releaseEvents() as $event) {
            $this->released[$id][] = $event;
        }
    }

    private function openBooks(PlacementPolicy $policy): void
    {
        $this->placementPolicy = $policy;
        $this->ledger = Ledger::open(LedgerId::fromString('saas-ledger'));
        $this->posted = [];
        $this->drainLedger();
    }

    private function drainLedger(): void
    {
        foreach ($this->requireLedger()->releaseEvents() as $event) {
            if ($event instanceof JournalEntryPosted) {
                $this->posted[] = $event;
            }
        }
    }

    /**
     * Checks an account nets to the expected signed balance, debits positive and
     * credits negative.
     */
    private function assertBooks(string $account, Money $expected): void
    {
        $net = Money::zero('GBP');

        foreach ($this->posted as $posted) {
            foreach ($posted->entry->lines as $line) {
                if ($line->account->code !== $account) {
                    continue;
                }

                $net = $line->isDebit() ? $net->plus($line->amount) : $net->minus($line->amount);
            }
        }

        if (!$net->isEqualTo($expected)) {
            throw new RuntimeException("Expected {$account} to net to {$expected}, but it nets to {$net}.");
        }
    }

    /** A balance the scenario reads as a positive amount, held as a credit in the books. */
    private static function credited(string $amount): Money
    {
        return Money::of($amount, 'GBP')->negated();
    }

    private static function exclusiveTax(string $amount): TaxLine
    {
        return new TaxLine(self::TAX, self::TAX, TaxTreatment::Exclusive, Money::of($amount, 'GBP'));
    }

    private function nextLineId(): LineId
    {
        $this->lineSequence++;

        return LineId::fromString("line-{$this->lineSequence}");
    }

    private function requireDocument(): Order
    {
        return $this->document ?? throw new RuntimeException('The scenario has no document.');
    }

    private function requireDocumentId(): OrderId
    {
        return $this->documentId ?? throw new RuntimeException('The scenario has no document.');
    }

    private function requireInvoiceId(): OrderId
    {
        return $this->invoiceId ?? throw new RuntimeException('The scenario has no invoice.');
    }

    private function requireBalance(): CustomerBalance
    {
        return $this->balance ?? throw new RuntimeException('The scenario has no customer balance.');
    }

    private function requireLedger(): Ledger
    {
        return $this->ledger ?? throw new RuntimeException('The scenario has no books.');
    }
}
