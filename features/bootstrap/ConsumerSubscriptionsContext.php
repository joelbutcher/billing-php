<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalTime;
use Brick\DateTime\TimeZone;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use Psl\Str;
use Psl\Vec;
use Superscript\Monads\Option\None;

use function Superscript\Monads\Option\Some;

/**
 * Acceptance steps for consumer subscriptions: a monthly box and an annual
 * membership, taxed inclusively or exclusively, credited, refunded and switched
 * mid-term.
 *
 * Every movement goes through production code: the real Ordering aggregate prices
 * each invoice and derives each credit's tax, the real placement and posting
 * policies build each entry, the real Refund aggregate produces each gateway refund fact
 * with the tax the step states, the real credit-note factory turns a netted credit into its fact, and the real
 * ledger stream records them. Assertions read the persisted ledger stream.
 *
 * Each invoice is kept as a real order stream. A credit note or a taxed refund
 * reads the line's position from that order, builds its document, and records its
 * relief on the order before anything is persisted, as a consumer's handler would.
 */
final class ConsumerSubscriptionsContext implements Context
{
    private const string GBP = 'GBP';

    private ?InMemoryMessageRepository $ledgerMessages = null;

    /** @var EventSourcedAggregateRootRepository<Ledger>|null */
    private ?EventSourcedAggregateRootRepository $ledgers = null;

    private ?ChartOfAccounts $chart = null;

    private ?PlacementPolicy $placement = null;

    private ?InMemoryMessageRepository $orderMessages = null;

    /** @var EventSourcedAggregateRootRepository<Order>|null */
    private ?EventSourcedAggregateRootRepository $orders = null;

    private int $sequence = 0;

    /**
     * Each invoice's order id, placement and gross, and the ids of its lines.
     *
     * @var array<string, array{order: OrderId, placed: OrderPlaced, gross: Money, lines: array<string, LineId>}>
     */
    private array $invoices = [];

    /** @var array<string, array<string, CreditableLine>> */
    private array $readings = [];

    private ?OrderLine $lastCredit = null;

    private ?DomainException $refusal = null;

    #[Given('the merchant keeps its books on the standard chart of accounts')]
    public function theMerchantBooksOnTheDefaultChart(): void
    {
        $this->open(new DefaultPlacementPolicy());
    }

    #[Given('the subscriber pays :gross GBP for :name on :date, including :tax GBP of :code')]
    public function theSubscriberPaysInclusive(
        string $gross,
        string $name,
        string $date,
        string $tax,
        string $code,
    ): void {
        $this->invoiceAndCharge($name, $date, [[
            'line-1',
            new OrderLine(
                self::lineId($name, 'line-1'),
                new None(),
                $name,
                1,
                self::gbp($gross),
                [],
                [new TaxLine(self::code($code), $code, TaxTreatment::Inclusive, self::gbp($tax))],
                self::gbp($gross),
            ),
        ]]);
    }

    #[Given('the subscriber pays :net GBP plus :tax GBP of :code for :name on :date')]
    public function theSubscriberPaysExclusive(string $net, string $tax, string $code, string $name, string $date): void
    {
        $this->invoiceAndCharge($name, $date, [[
            'line-1',
            self::exclusiveLine(self::lineId($name, 'line-1'), $name, $net, $tax, $code),
        ]]);
    }

    #[Given('the subscriber pays for :name on :date, with :code on each line:')]
    public function theSubscriberPaysForSeveralLines(string $name, string $date, string $code, TableNode $table): void
    {
        $lines = [];

        foreach ($table->getHash() as $row) {
            $key = $row['line'] ?? '';

            if ($key === '') {
                throw new RuntimeException('Every line needs a name.');
            }

            $lines[] = [
                $key,
                self::exclusiveLine(self::lineId($name, $key), $key, $row['net'] ?? '', $row['tax'] ?? '', $code),
            ];
        }

        $this->invoiceAndCharge($name, $date, $lines);
    }

    #[Given('the merchant notes how much of :name is left to credit')]
    public function theMerchantReadsTheCreditPosition(string $name): void
    {
        $this->readings[$name] = [];

        foreach (Vec\keys($this->invoice($name)['lines']) as $key) {
            $this->readings[$name][$key] = $this->position($name, $key);
        }
    }

    #[When('a credit note credits :net GBP of :name before tax on :date')]
    public function aCreditNoteCreditsNet(string $net, string $name, string $date): void
    {
        $this->creditNote($name, $date, [['line-1', self::gbp($net), $this->position($name, 'line-1')]]);
    }

    /**
     * The note is built from the position read earlier, and passes its own check
     * against it. The original order counts every relief already recorded, so it
     * is the one that refuses.
     */
    #[When('a credit note credits :net GBP of :name before tax on :date, using the figures noted earlier')]
    public function aCreditNoteCreditsFromAStalePosition(string $net, string $name, string $date): void
    {
        $position = $this->readings[$name]['line-1'] ?? throw new RuntimeException("Nothing was read for {$name}.");
        $this->refusal = null;

        try {
            $this->creditNote($name, $date, [['line-1', self::gbp($net), $position]]);
        } catch (DomainException $refusal) {
            $this->refusal = $refusal;
        }
    }

    /**
     * The consumer states the credit's gross and the tax inside it. The credit
     * line takes the net (gross less the stated tax) and the stated tax as given;
     * the order refuses either one if the position cannot bear it.
     */
    #[When('a credit note credits :gross GBP of :name on :date, including :tax GBP of :code')]
    public function aCreditNoteCreditsGrossWithTax(
        string $gross,
        string $name,
        string $date,
        string $tax,
        string $code,
    ): void {
        $net = self::gbp($gross)->minus(self::gbp($tax));

        $this->creditNote($name, $date, [[
            'line-1',
            $net,
            $this->position($name, 'line-1'),
            [new TaxTotal($code, self::gbp($tax))],
        ]]);
    }

    #[When('a credit note credits every line of :name in full on :date')]
    public function aCreditNoteCreditsEveryLine(string $name, string $date): void
    {
        $credits = [];

        foreach (Vec\keys($this->invoice($name)['lines']) as $key) {
            $position = $this->position($name, $key);
            $credits[] = [$key, $position->remainingNet(), $position];
        }

        $this->creditNote($name, $date, $credits);
    }

    #[When(
        'an adjustment on :date credits :net GBP of :name before tax and charges :chargeNet GBP plus :chargeTax GBP of :code',
    )]
    public function anAdjustmentCreditsAndCharges(
        string $date,
        string $net,
        string $name,
        string $chargeNet,
        string $chargeTax,
        string $code,
    ): void {
        $order = $this->draft(OrderOrigin::Adjustment);
        $position = $this->position($name, 'line-1');
        // The core credits whatever tax it is handed; the original line's rate is
        // the business's rule here, so ask the position for that share.
        $taxes = $position->taxFor(self::gbp($net));
        $creditLine = LineId::fromString('credit-' . $this->sequence);
        $order->creditLine($creditLine, $position, self::gbp($net), $taxes, 'unused term of ' . $name);
        $order->addLine(self::exclusiveLine(
            LineId::fromString('charge-' . $this->sequence),
            'new term',
            $chargeNet,
            $chargeTax,
            $code,
        ));
        $order->place(self::at($date));
        $this->relieve($name, [[
            'line-1',
            self::gbp($net),
            $taxes,
            RelievingDocument::creditNote($order->aggregateRootId(), $creditLine),
        ]]);
        $this->post($order, $date);
    }

    /**
     * The consumer states the tax inside the refund, and passes the refunded line's
     * credit position to bound it. The refund is settled by the provider's webhook,
     * and the fact it produces carries the stated tax.
     */
    #[When('the card is refunded :amount GBP for :name on :date, including :tax GBP of :code')]
    public function theGatewayRefunds(string $amount, string $name, string $date, string $tax, string $code): void
    {
        $this->refundToCard($name, self::gbp($amount), [new TaxTotal(self::code($code), self::gbp($tax))], $date);
    }

    /**
     * The consumer works out the refund's tax from the line's credit position, at the
     * rate the line was charged, and states it on the refund.
     */
    #[When('the merchant refunds :net GBP of :name before tax to the card on :date, with the tax charged on it')]
    public function theMerchantRefundsWithTheLinesTax(string $net, string $name, string $date): void
    {
        $taxes = $this->position($name, 'line-1')->taxFor(self::gbp($net));
        $gross = self::gbp($net);

        foreach ($taxes as $tax) {
            $gross = $gross->plus($tax->amount);
        }

        $this->refundToCard($name, $gross, $taxes, $date);
    }

    /** Tax owed sits as a credit on the code's tax-liability account. */
    #[Then('the merchant owes :amount GBP of :code')]
    public function theMerchantOwesTax(string $amount, string $code): void
    {
        $this->assertAccount("tax_liability:{$code}", self::gbp($amount)->negated(), "{$code} owed");
    }

    #[Then('the merchant owes no :code')]
    public function theMerchantOwesNoTax(string $code): void
    {
        $this->assertAccount("tax_liability:{$code}", Money::zero(self::GBP), "{$code} owed");
    }

    /** Refunds are a debit against sales. */
    #[Then('the merchant has refunded :amount GBP of sales')]
    public function theMerchantHasRefunded(string $amount): void
    {
        $this->assertAccount('refunds', self::gbp($amount), 'sales refunded');
    }

    /** Credit notes are a debit against sales. */
    #[Then('the merchant has credited :amount GBP of sales')]
    public function theMerchantHasCredited(string $amount): void
    {
        $this->assertAccount('credit_notes', self::gbp($amount), 'sales credited');
    }

    /** What the card provider holds for the merchant sits on its clearing account. */
    #[Then('nothing is left with the card provider')]
    public function nothingIsLeftWithTheCardProvider(): void
    {
        $this->assertAccount('gateway_clearing:stripe', Money::zero(self::GBP), 'money left with stripe');
    }

    /** Revenue is earned as a credit. */
    #[Then('the merchant has earned :amount GBP')]
    public function theMerchantHasEarned(string $amount): void
    {
        $this->assertAccount('revenue', self::gbp($amount)->negated(), 'revenue earned');
    }

    /** What the subscriber owes sits as a debit on accounts receivable. */
    #[Then('the subscriber owes :amount GBP')]
    public function theSubscriberOwes(string $amount): void
    {
        $this->assertAccount('accounts_receivable', self::gbp($amount), 'owed by the subscriber');
    }

    #[Then('the output tax for :month is :amount GBP owed')]
    public function theOutputTaxOwed(string $month, string $amount): void
    {
        $this->assertOutputTax($month, self::gbp($amount));
    }

    #[Then('the output tax for :month is :amount GBP back to the merchant')]
    public function theOutputTaxBack(string $month, string $amount): void
    {
        $this->assertOutputTax($month, self::gbp($amount)->negated());
    }

    /** The invoice's own tax totals, which a tax return reads, keep every code even at zero. */
    #[Then('the invoice for :name shows :amount GBP of :code')]
    public function theInvoiceShowsTheCode(string $name, string $amount, string $code): void
    {
        foreach ($this->invoice($name)['placed']->totals->taxes as $tax) {
            if ($tax->code !== $code) {
                continue;
            }

            if (!$tax->amount->isEqualTo(self::gbp($amount))) {
                throw new RuntimeException("Expected {$code} at GBP {$amount} on the invoice, but {$tax->amount}.");
            }

            return;
        }

        throw new RuntimeException("The invoice for {$name} carries no {$code} code.");
    }

    #[Then('the credit note takes :amount GBP off the :code owed')]
    public function theCreditNoteTakesOffTax(string $amount, string $code): void
    {
        $relieved = $this->lastCreditTax($code);

        if (!$relieved->isEqualTo(self::gbp($amount))) {
            throw new RuntimeException(
                "Expected the credit note to take GBP {$amount} off the {$code} owed, but it takes off {$relieved}.",
            );
        }
    }

    #[Then('the credit note gives back :gross GBP, including :tax GBP of :code')]
    public function theCreditNoteGivesBack(string $gross, string $tax, string $code): void
    {
        $credit = $this->lastCredit ?? throw new RuntimeException('No credit note was raised.');
        $returned = $credit->lineTotal->negated();
        $relieved = $this->lastCreditTax($code);

        if (!$returned->isEqualTo(self::gbp($gross)) || !$relieved->isEqualTo(self::gbp($tax))) {
            throw new RuntimeException(
                "Expected a credit of GBP {$gross} including GBP {$tax} of {$code}, but the nearest the credit line "
                . "reaches is {$returned} including {$relieved}: no net credit returns GBP {$gross}.",
            );
        }
    }

    #[Then('the credit note is refused because :name has too little left to credit')]
    public function theCreditNoteIsRefused(string $name): void
    {
        if ($this->refusal !== null) {
            return;
        }

        $position = $this->position($name, 'line-1');

        throw new RuntimeException(
            "The credit note was accepted: {$name} is now credited {$position->creditedNet} net against "
            . "{$position->chargedNet} charged.",
        );
    }

    /** Checks one account's balance across every posted entry: debits less credits. */
    private function assertAccount(string $account, Money $expected, string $what): void
    {
        $net = Money::zero(self::GBP);

        foreach ($this->postedEntries() as $entry) {
            foreach ($entry->lines as $line) {
                if ($line->account->code !== $account) {
                    continue;
                }

                $net = $line->isDebit() ? $net->plus($line->amount) : $net->minus($line->amount);
            }
        }

        if (!$net->isEqualTo($expected)) {
            throw new RuntimeException("Expected {$account} ({$what}) to net to {$expected}, but it nets to {$net}.");
        }
    }

    /** Output tax for a calendar month: tax-liability credits less debits, by entry date. */
    private function assertOutputTax(string $month, Money $expected): void
    {
        $owed = Money::zero(self::GBP);

        foreach ($this->postedEntries() as $entry) {
            $entryMonth = (string) $entry->occurredAt->atTimeZone(TimeZone::utc())->getDate()->getYearMonth();

            if ($entryMonth !== $month) {
                continue;
            }

            foreach ($entry->lines as $line) {
                if (!Str\starts_with($line->account->code, 'tax_liability:')) {
                    continue;
                }

                $owed = $line->isDebit() ? $owed->minus($line->amount) : $owed->plus($line->amount);
            }
        }

        if (!$owed->isEqualTo($expected)) {
            throw new RuntimeException(
                "Expected {$expected} of output tax owed in {$month}, but the ledger shows {$owed}.",
            );
        }
    }

    private function open(PlacementPolicy $placement): void
    {
        $this->orderMessages = new InMemoryMessageRepository();
        $this->orders = new EventSourcedAggregateRootRepository(
            Order::class,
            $this->orderMessages,
            classNameInflector: BillingClassNames::inflector(),
        );
        $this->ledgerMessages = new InMemoryMessageRepository();
        $this->ledgers = new EventSourcedAggregateRootRepository(
            Ledger::class,
            $this->ledgerMessages,
            classNameInflector: BillingClassNames::inflector(),
        );
        $this->chart = new DefaultChartOfAccounts();
        $this->placement = $placement;
        $this->sequence = 0;
        $this->invoices = [];
        $this->readings = [];
        $this->lastCredit = null;
        $this->refusal = null;

        $this->ledgers->persist(Ledger::open(self::ledgerId()));
    }

    /**
     * Places a recurring invoice, journals its placement, and posts the card charge
     * that pays it in full.
     *
     * @param list<array{string, OrderLine}> $lines
     */
    private function invoiceAndCharge(string $name, string $date, array $lines): void
    {
        $orderId = OrderId::fromString($name);
        $order = Order::draft(
            new DraftOrder(
                $orderId,
                CustomerId::fromString('subscriber-1'),
                OrderOrigin::RecurringInvoice,
                Currency::of(self::GBP),
            ),
        );

        $ids = [];

        foreach ($lines as [$key, $line]) {
            $order->addLine($line);
            $ids[$key] = $line->lineId;
        }

        $order->place(self::at($date));
        $placed = $this->post($order, $date);
        $gross = $placed->totals->amountDue;

        $this->invoices[$name] = [
            'order' => $orderId,
            'placed' => $placed,
            'gross' => $gross,
            'lines' => $ids,
        ];

        $this->postTransaction(
            new Transaction(
                TransactionId::fromString('txn-charge-' . $name),
                new Charge(),
                $gross,
                self::chargeRef($name),
                new Provenance(ProvenanceType::Payment, 'pay-' . $name),
                self::at($date),
            ),
        );
    }

    /**
     * One credit-note document crediting the given lines, its netted credit posted
     * to the customer's balance through the real factory.
     *
     * The note is built and placed first, then its relief is recorded on the
     * original order, and only then is anything persisted: a refusal from either
     * leaves both streams untouched.
     *
     * A credit with no stated tax takes the original line's share of its net,
     * which is the merchant's rule in these scenarios, not the core's.
     *
     * @param list<array{0: string, 1: Money, 2: CreditableLine, 3?: list<TaxTotal>}> $credits original line key,
     *     net, position and, optionally, the tax the consumer states
     */
    private function creditNote(string $name, string $date, array $credits): void
    {
        $order = $this->draft(OrderOrigin::CreditNote);
        $reliefs = [];

        foreach ($credits as $credit) {
            [$key, $net, $position] = $credit;
            $taxes = $credit[3] ?? $position->taxFor($net);

            $creditLine = LineId::fromString("credit-{$this->sequence}-{$key}");

            $order->creditLine($creditLine, $position, $net, $taxes, "credit against {$name} {$key}");
            $reliefs[] = [$key, $net, $taxes, RelievingDocument::creditNote($order->aggregateRootId(), $creditLine)];
        }

        $order->place(self::at($date));
        $this->relieve($name, $reliefs);
        $this->post($order, $date);
    }

    /**
     * Records each relief on the invoice's own order and persists it. The order
     * refuses a relief its line cannot bear, before anything else is stored.
     *
     * @param list<array{string, Money, list<TaxTotal>, RelievingDocument}> $reliefs original line key, net, tax
     *     and the document line that carries the relief
     */
    private function relieve(string $name, array $reliefs): void
    {
        $original = $this->requireOrders()->retrieve($this->invoice($name)['order']);

        foreach ($reliefs as [$key, $net, $taxes, $relievedBy]) {
            $original->recordLineCredit($this->lineIdOf($name, $key), $net, $taxes, $relievedBy);
        }

        $this->requireOrders()->persist($original);
    }

    private function draft(OrderOrigin $origin): Order
    {
        $this->sequence++;

        return Order::draft(
            new DraftOrder(
                OrderId::fromString('document-' . $this->sequence),
                CustomerId::fromString('subscriber-1'),
                $origin,
                Currency::of(self::GBP),
            ),
        );
    }

    /**
     * Persists the order, then journals what placing it recorded: its placement
     * entry, if it moved anything, and the credit-note fact for any credit it
     * netted to.
     */
    private function post(Order $order, string $date): OrderPlaced
    {
        $placed = null;
        $netted = null;
        $this->requireOrders()->persist($order);
        $messages = $this->orderMessages ?? throw new RuntimeException('The scenario has no orders.');

        foreach ($messages->retrieveAll($order->aggregateRootId()) as $message) {
            $event = $message->payload();

            if ($event instanceof OrderPlaced) {
                $placed = $event;
            }

            if ($event instanceof OrderNettedToCredit) {
                $netted = $event;
            }

            if ($event instanceof OrderCreditLineAdded) {
                $this->lastCredit = $event->line;
            }
        }

        $placed ??= throw new RuntimeException('Placing an order must release billing.order.placed.');
        $source = JournalSource::fromEvent('billing.order.placed:' . $order->aggregateRootId()->toString());
        $entry = $this->requirePlacement()->postPlacement(
            $source,
            self::at($date),
            $placed->totals,
            $this->requireChart(),
        );

        if ($entry->isSome()) {
            $this->recordEntry($source, $entry->expect('just checked'));
        }

        if ($netted !== null) {
            $this->postTransaction(CreditNoteTransactionFactory::forNettedCredit(
                $netted,
                CustomerBalanceId::fromString('cbal-subscriber-1'),
                new ExternalRef(Provider::fromString('internal'), 'balance', 'subscriber-1'),
                $this->nextTransactionId(),
                self::at($date),
            ));
        }

        return $placed;
    }

    /**
     * Refunds `$gross` of the invoice's first line to the card, stating `$taxes`
     * against the line's position, and posts the fact the refund produces.
     *
     * The refund is requested against the position read from the original order,
     * and its relief is recorded on that order before the refund goes any further.
     *
     * @param list<TaxTotal> $taxes
     */
    private function refundToCard(string $name, Money $gross, array $taxes, string $date): void
    {
        $invoice = $this->invoice($name);
        $position = $this->position($name, 'line-1');
        $refundId = RefundId::fromString('ref-' . $name);
        $refund = Refund::request(
            new RequestRefund(
                $refundId,
                RefundedCharge::of(
                    PaymentId::fromString('pay-' . $name),
                    TransactionId::fromString('txn-charge-' . $name),
                    self::chargeRef($name),
                ),
                $gross,
                RefundReason::CustomerRequest,
                new ChargeRefundability($invoice['gross'], Money::zero(self::GBP)),
                RefundRoute::toGateway(),
                Some($this->lineIdOf($name, 'line-1')),
                $taxes,
                Some($position),
            ),
        )->expect('the refund and its tax fit the charge and the line');

        $tax = Money::zero(self::GBP);

        foreach ($taxes as $stated) {
            $tax = $tax->plus($stated->amount);
        }

        $this->relieve($name, [[
            'line-1',
            $gross->minus($tax),
            $taxes,
            RelievingDocument::refund($refundId, $this->lineIdOf($name, 'line-1')),
        ]]);

        $refund->succeedFromGateway(
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're-' . $name),
            $this->nextTransactionId(),
            self::at($date),
        );

        $this->postTransaction($refund->producedTransaction()->expect('a succeeded refund produces its fact'));
    }

    /** The credit position of one invoice line, as its order holds it now. */
    private function position(string $name, string $key): CreditableLine
    {
        return $this
            ->requireOrders()
            ->retrieve($this->invoice($name)['order'])
            ->creditPosition($this->lineIdOf($name, $key));
    }

    private function lineIdOf(string $name, string $key): LineId
    {
        return $this->invoice($name)['lines'][$key] ?? throw new RuntimeException("{$name} has no line {$key}.");
    }

    private function lastCreditTax(string $code): Money
    {
        $credit = $this->lastCredit ?? throw new RuntimeException('No credit note was raised.');
        $taxes = Vec\filter($credit->taxLines, static fn(TaxLine $tax): bool => $tax->code === $code);

        return ($taxes[0] ?? throw new RuntimeException("The credit carries no {$code}."))->amount->negated();
    }

    private function postTransaction(Transaction $transaction): void
    {
        $ledger = $this->retrieveLedger();
        $ledger
            ->recordTransaction($transaction, new DefaultPostingPolicy()->post($transaction, $this->requireChart()))
            ->expect('every period is open in these scenarios');
        $this->requireLedgers()->persist($ledger);
    }

    private function recordEntry(JournalSource $source, JournalEntry $entry): void
    {
        $ledger = $this->retrieveLedger();
        $ledger->recordEntry($source, $entry)->expect('every period is open in these scenarios');
        $this->requireLedgers()->persist($ledger);
    }

    /** @return list<JournalEntry> */
    private function postedEntries(): array
    {
        $messages = $this->ledgerMessages ?? throw new RuntimeException('The scenario has no ledger.');
        $entries = [];

        foreach ($messages->retrieveAll(self::ledgerId()) as $message) {
            $event = $message->payload();

            if ($event instanceof JournalEntryPosted) {
                $entries[] = $event->entry;
            }
        }

        return $entries;
    }

    /**
     * @return array{order: OrderId, placed: OrderPlaced, gross: Money, lines: array<string, LineId>}
     */
    private function invoice(string $name): array
    {
        return $this->invoices[$name] ?? throw new RuntimeException("No invoice called {$name} was placed.");
    }

    private static function exclusiveLine(
        LineId $id,
        string $description,
        string $net,
        string $tax,
        string $code,
    ): OrderLine {
        if ($description === '') {
            throw new RuntimeException('A line needs a description.');
        }

        return new OrderLine(
            $id,
            new None(),
            $description,
            1,
            self::gbp($net),
            [],
            [new TaxLine(self::code($code), $code, TaxTreatment::Exclusive, self::gbp($tax))],
            self::gbp($net)->plus(self::gbp($tax)),
        );
    }

    private static function lineId(string $name, string $key): LineId
    {
        return LineId::fromString("{$name}-{$key}");
    }

    private static function chargeRef(string $name): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch-' . $name);
    }

    /** @return non-empty-string */
    private static function code(string $code): string
    {
        return $code !== '' ? $code : throw new RuntimeException('A tax code cannot be empty.');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, self::GBP);
    }

    private static function at(string $date): Instant
    {
        return LocalDate::parse($date)->atTime(LocalTime::midnight())->atTimeZone(TimeZone::utc())->getInstant();
    }

    private static function ledgerId(): LedgerId
    {
        return LedgerId::fromString('merchant-ledger');
    }

    private function nextTransactionId(): TransactionId
    {
        $this->sequence++;

        return TransactionId::fromString('txn-' . $this->sequence);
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

    /** @return EventSourcedAggregateRootRepository<Order> */
    private function requireOrders(): EventSourcedAggregateRootRepository
    {
        return $this->orders ?? throw new RuntimeException('The scenario has no orders.');
    }

    private function requireChart(): ChartOfAccounts
    {
        return $this->chart ?? throw new RuntimeException('The scenario has no ledger.');
    }

    private function requirePlacement(): PlacementPolicy
    {
        return $this->placement ?? throw new RuntimeException('The scenario has no ledger.');
    }
}
