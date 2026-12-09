<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\TimeZone;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\DeferredRevenuePlacementPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\Events\TransactionRecorded;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use Superscript\Monads\Option\None;

/**
 * Acceptance steps for the Ledger context and the Ordering → Ledger
 * placement flow. Every posting goes through a PRODUCTION policy, is persisted
 * through a real EventSauce repository, and every assertion reads back from
 * the persisted message stream — never from objects the steps built locally.
 */
final class LedgerContext implements Context
{
    private ?InMemoryMessageRepository $messages = null;

    /** @var EventSourcedAggregateRootRepository<Ledger>|null */
    private ?EventSourcedAggregateRootRepository $repository = null;

    private ?LedgerId $ledgerId = null;

    private ?ChartOfAccounts $chart = null;

    private ?DefaultPostingPolicy $policy = null;

    private ?PlacementPolicy $placement = null;

    private ?string $placementReference = null;

    private ?UnroutablePayout $refusal = null;

    private ?ClosedAccountingPeriod $periodRefusal = null;

    private ?string $closeRefusal = null;

    #[Given('an open ledger with the merchant chart')]
    public function anOpenLedgerWithTheMerchantChart(): void
    {
        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy());
    }

    #[Given('an open ledger with the merchant chart and payout bank :bank')]
    public function anOpenLedgerWithPayoutBank(string $bank): void
    {
        if ($bank === '') {
            throw new RuntimeException('A payout bank reference cannot be empty.');
        }

        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy(new SingleBank($bank)));
    }

    /**
     * The substitutable recognition seam. Nothing about the ledger changes
     * — same chart, same aggregate, same event source — only which account takes
     * the net. The default stays immediate recognition; a consumer whose
     * obligation stretches past placement registers this one instead.
     */
    #[Given('an open ledger with the merchant chart deferring revenue recognition')]
    public function anOpenLedgerDeferringRevenueRecognition(): void
    {
        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy());
        $this->placement = new DeferredRevenuePlacementPolicy();
    }

    #[Given('an open ledger with the merchant chart routing payouts by currency:')]
    public function anOpenLedgerRoutingPayoutsByCurrency(TableNode $table): void
    {
        $routing = new BankPerCurrency();

        foreach ($table->getHash() as $row) {
            $routing = $routing->route($row['currency'] ?? '', $row['bank'] ?? '');
        }

        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy($routing));
    }

    #[Given('an open ledger with the agency chart')]
    public function anOpenLedgerWithTheAgencyChart(): void
    {
        $this->openLedger(new AgencyChartOfAccounts(), new DefaultPostingPolicy());
    }

    #[When('an order placement of :amount GBP is journalled from event :reference')]
    public function anOrderPlacementIsJournalled(string $amount, string $reference): void
    {
        if ($reference === '') {
            throw new RuntimeException('A placement reference cannot be empty.');
        }

        $this->journalPlacement(new OrderTotals(Money::of($amount, 'GBP'), []), $reference);
    }

    #[When('a placed order worth :amount GBP has its placement journalled to the ledger')]
    public function aPlacedOrderHasItsPlacementJournalled(string $amount): void
    {
        $order = Order::draft(
            new DraftOrder(
                OrderId::fromString('order-x'),
                CustomerId::fromString('cus-x'),
                OrderOrigin::Checkout,
                Currency::of('GBP'),
            ),
        );
        $order->addLine(
            new OrderLine(
                LineId::fromString('line-x'),
                new None(),
                'item',
                1,
                Money::of($amount, 'GBP'),
                [],
                [],
                Money::of($amount, 'GBP'),
            ),
        );
        $order->place(Instant::of(1_750_000_000));

        $this->placementReference = 'billing.order.placed:' . $order->aggregateRootId()->toString();
        $this->journalPlacement($this->releasedPlacement($order)->totals, $this->placementReference);
    }

    /**
     * The totals come from the REAL placement event released by the production
     * Ordering aggregate — never from a value the step holds.
     */
    private function releasedPlacement(Order $order): OrderPlaced
    {
        $placed = null;

        foreach ($order->releaseEvents() as $event) {
            if (!$event instanceof OrderPlaced) {
                continue;
            }

            $placed = $event;
        }

        return $placed ?? throw new RuntimeException('Placing the order must release an OrderPlaced event.');
    }

    #[When('an order placement of :amount GBP is journalled from event :reference with tax:')]
    public function anOrderPlacementWithTaxIsJournalled(string $amount, string $reference, TableNode $table): void
    {
        if ($reference === '') {
            throw new RuntimeException('A placement reference cannot be empty.');
        }

        $taxes = [];

        foreach ($table->getHash() as $row) {
            $code = $row['code'] ?? '';

            if ($code === '') {
                throw new RuntimeException('A tax code cannot be empty.');
            }

            $taxes[] = new TaxTotal($code, Money::of($row['amount'] ?? '0.00', 'GBP'));
        }

        $this->journalPlacement(new OrderTotals(Money::of($amount, 'GBP'), $taxes), $reference);
    }

    /**
     * The whole taxed-placement path in one step, through PRODUCTION code: a
     * taxed line is priced by the real Ordering aggregate, the tax breakdown
     * rides the real OrderPlaced event, and the real placement policy splits
     * the entry.
     */
    #[When(
        'a placed order of :net GBP plus :tax GBP of :code tax, discounted by :discount GBP, has its placement journalled',
    )]
    public function aTaxedPlacedOrderHasItsPlacementJournalled(
        string $net,
        string $tax,
        string $code,
        string $discount,
    ): void {
        if ($code === '') {
            throw new RuntimeException('A tax code cannot be empty.');
        }

        $order = Order::draft(
            new DraftOrder(
                OrderId::fromString('order-t'),
                CustomerId::fromString('cus-t'),
                OrderOrigin::Checkout,
                Currency::of('GBP'),
            ),
        );
        $order->addLine(
            new OrderLine(
                LineId::fromString('line-t'),
                new None(),
                'taxed item',
                1,
                Money::of($net, 'GBP'),
                [],
                [new TaxLine($code, $code, TaxTreatment::Exclusive, Money::of($tax, 'GBP'))],
                Money::of($net, 'GBP')->plus(Money::of($tax, 'GBP')),
            ),
        );
        $order->applyDiscount(
            new DiscountSnapshot(new None(), 'Promo', DiscountKind::Fixed, Money::of($discount, 'GBP')),
        );
        $order->place(Instant::of(1_750_000_000));

        $this->placementReference = 'billing.order.placed:' . $order->aggregateRootId()->toString();
        $this->journalPlacement($this->releasedPlacement($order)->totals, $this->placementReference);
    }

    #[When('a :type transaction of :amount GBP from provider :provider is recorded')]
    public function aTransactionIsRecorded(string $type, string $amount, string $provider): void
    {
        $transaction = new Transaction(
            TransactionId::fromString('txn-1'),
            match ($type) {
                'charge' => new Charge(),
                'payout' => new Payout(),
                'refund' => new Refund(),
                'fee' => new Fee(),
                'fee_reversal' => new FeeReversal(),
                'payout_reversal' => new PayoutReversal(),
                'write_off' => new WriteOff(),
                default => throw new RuntimeException("Unmapped transaction type {$type}."),
            },
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString($provider), 'ref', 'ext-1'),
            new Provenance(ProvenanceType::Payment, 'pay-1'),
            Instant::of(1_750_000_000),
        );
        $entry = $this->requirePolicy()->post($transaction, $this->requireChart());

        $ledger = $this->retrieveLedger();
        $ledger->recordTransaction($transaction, $entry);
        $this->requireRepository()->persist($ledger);
    }

    /**
     * The credit's ledger fact is derived by PRODUCTION code
     * ({@see CreditSource::toLedgerTransactionType()}), not chosen by this step —
     * so the scenario proves the mapping rather than restating it.
     */
    #[When('a balance credit of :amount GBP from source :source is recorded')]
    public function aBalanceCreditFromSourceIsRecorded(string $amount, string $source): void
    {
        $credit = CreditSource::from($source);

        $transaction = new Transaction(
            TransactionId::fromString('txn-credit'),
            $credit->toLedgerTransactionType(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal-1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal-1'),
            Instant::of(1_750_000_000),
        );

        $ledger = $this->retrieveLedger();
        $ledger->recordTransaction($transaction, $this->requirePolicy()->post($transaction, $this->requireChart()));
        $this->requireRepository()->persist($ledger);
    }

    /**
     * The taxed credit-note path through PRODUCTION code end to end: the real Ordering
     * aggregate places a taxed return that nets below zero and raises the credit,
     * tax and all, on `billing.order.netted_to_credit`; the real factory turns that event
     * into the credit-note fact; the real posting policy posts it. Nothing here
     * names the tax a second time.
     */
    #[When('a credit note returning :amount GBP including :tax GBP of :code tax is credited to the customer balance')]
    public function aNettedCreditIsDisposedOfToTheCustomerBalance(string $amount, string $tax, string $code): void
    {
        $this->creditTheNettedCreditOf([[$amount, $code, $tax]]);
    }

    /**
     * The same path for a document of several lines, one tax code each — so a
     * charge line the credit outweighs can leave its code on the credit as tax
     * still owed.
     */
    #[When('a credit note with these lines is credited to the customer balance:')]
    public function aNettedCreditOfSeveralLinesIsDisposedOfToTheCustomerBalance(TableNode $table): void
    {
        $lines = [];

        foreach ($table->getHash() as $row) {
            $lines[] = [$row['gross'] ?? '', $row['code'] ?? '', $row['tax'] ?? ''];
        }

        $this->creditTheNettedCreditOf($lines);
    }

    /**
     * The taxed credit-note path through PRODUCTION code end to end: the real Ordering
     * aggregate places a taxed return that nets below zero and raises the credit,
     * tax and all, on `billing.order.netted_to_credit`; the real factory turns that event
     * into the credit-note fact; the real posting policy posts it, and the real
     * ledger records it. Nothing here names the tax a second time.
     *
     * @param list<array{string, string, string}> $lines gross, tax code and tax per line
     */
    private function creditTheNettedCreditOf(array $lines): void
    {
        $order = Order::draft(
            new DraftOrder(
                OrderId::fromString('order-cn'),
                CustomerId::fromString('cus-cn'),
                OrderOrigin::CreditNote,
                Currency::of('GBP'),
            ),
        );

        foreach ($lines as $index => [$gross, $code, $tax]) {
            if ($code === '') {
                throw new RuntimeException('A tax code cannot be empty.');
            }

            $order->addLine(
                new OrderLine(
                    LineId::fromString("line-cn-{$index}"),
                    new None(),
                    "credit note line {$index}",
                    1,
                    Money::of($gross, 'GBP'),
                    [],
                    [new TaxLine($code, $code, TaxTreatment::Inclusive, Money::of($tax, 'GBP'))],
                    Money::of($gross, 'GBP'),
                ),
            );
        }

        $order->place(Instant::of(1_750_000_000));

        $netted = null;

        foreach ($order->releaseEvents() as $event) {
            if (!$event instanceof OrderNettedToCredit) {
                continue;
            }

            $netted = $event;
        }

        $transaction = CreditNoteTransactionFactory::forNettedCredit(
            $netted ?? throw new RuntimeException('Placing the return must raise the excess as customer credit.'),
            CustomerBalanceId::fromString('cbal-cn'),
            new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal-cn'),
            TransactionId::fromString('txn-credit-note'),
            Instant::of(1_750_000_000),
        );

        $ledger = $this->retrieveLedger();
        $ledger->recordTransaction($transaction, $this->requirePolicy()->post($transaction, $this->requireChart()));
        $this->requireRepository()->persist($ledger);
    }

    #[When('the accounting period :label is closed at :closesAt UTC')]
    public function theAccountingPeriodIsClosedAt(string $label, string $closesAt): void
    {
        if ($label === '') {
            throw new RuntimeException('An accounting period label cannot be empty.');
        }

        $ledger = $this->retrieveLedger();

        try {
            $ledger->closePeriod(new AccountingPeriod($label, self::utc($closesAt)));
        } catch (LogicException $refusal) {
            $this->closeRefusal = $refusal->getMessage();

            return;
        }

        $this->requireRepository()->persist($ledger);
    }

    #[When('an order placement of :amount GBP dated :occurredAt UTC is journalled from event :reference')]
    public function anOrderPlacementDatedIsJournalled(string $amount, string $occurredAt, string $reference): void
    {
        if ($reference === '') {
            throw new RuntimeException('A placement reference cannot be empty.');
        }

        $source = JournalSource::fromEvent($reference);
        $entry = $this
            ->requirePlacementPolicy()
            ->postPlacement(
                $source,
                self::utc($occurredAt),
                new OrderTotals(Money::of($amount, 'GBP'), []),
                $this->requireChart(),
            )
            ->expect('this placement must post an entry');

        $ledger = $this->retrieveLedger();

        // The refusal is a value, so the step BRANCHES on it exactly as a real
        // handler would — nothing is caught, and a `persist` on the refused path
        // would be a visible bug rather than a swallowed exception.
        $refusal = $ledger->recordEntry($source, $entry)->err();

        if ($refusal->isSome()) {
            $this->periodRefusal = $refusal->expect('the branch above proves it is Some');

            return;
        }

        $this->requireRepository()->persist($ledger);
    }

    /**
     * A payout in an explicit currency, under its own transaction id, so one
     * scenario can record several without tripping the record-once guard.
     * The refusal is captured rather than thrown so the Then step can assert on
     * it — and so the assertion that NOTHING was persisted still runs.
     */
    #[When('a payout of :amount in :currency is recorded as :transactionId')]
    public function aPayoutInACurrencyIsRecorded(string $amount, string $currency, string $transactionId): void
    {
        if ($transactionId === '' || $currency === '') {
            throw new RuntimeException('A payout needs a transaction id and a currency.');
        }

        $transaction = new Transaction(
            TransactionId::fromString($transactionId),
            new Payout(),
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString('stripe'), 'payout', $transactionId),
            new Provenance(ProvenanceType::Settlement, 'set-1'),
            Instant::of(1_750_000_000),
        );

        try {
            $entry = $this->requirePolicy()->post($transaction, $this->requireChart());
        } catch (UnroutablePayout $refusal) {
            $this->refusal = $refusal;

            return;
        }

        $ledger = $this->retrieveLedger();
        $ledger->recordTransaction($transaction, $entry);
        $this->requireRepository()->persist($ledger);
    }

    #[When(
        'a collected payment of :total GBP for principal :principal is journalled as :onward GBP owed onward, :fee GBP fee and :commission GBP commission',
    )]
    public function aCollectedPaymentIsJournalled(
        string $total,
        string $principal,
        string $onward,
        string $fee,
        string $commission,
    ): void {
        $chart = $this->requireChart();

        if (!$chart instanceof AgencyChartOfAccounts) {
            throw new RuntimeException('The agency scenario requires the agency chart.');
        }

        $components = new AgencyComponents(
            Provider::fromString($principal),
            Money::of($onward, 'GBP'),
            Money::of($fee, 'GBP'),
            Money::of($commission, 'GBP'),
        );

        if (!$components->total()->isEqualTo(Money::of($total, 'GBP'))) {
            throw new RuntimeException('The component split must sum to the collected payment.');
        }

        $entry = new AgencyPostingPolicy()->postPlacement(
            JournalSource::fromEvent('billing.order.placed:order-cm'),
            Instant::of(1_750_000_000),
            $components,
            $chart,
        );

        $ledger = $this->retrieveLedger();
        $ledger->recordEntry($entry->source, $entry);
        $this->requireRepository()->persist($ledger);
    }

    #[When('that entry is reversed under event :reference')]
    public function thatEntryIsReversedUnderEvent(string $reference): void
    {
        if ($reference === '') {
            throw new RuntimeException('A reversal reference cannot be empty.');
        }

        $reversal = $this->lastPostedEntry()->reversedAs(
            JournalSource::fromEvent($reference),
            Instant::of(1_750_000_500),
        );

        $ledger = $this->retrieveLedger();

        // The refusal is a value, so the step BRANCHES on it exactly as a real
        // handler would — nothing is caught, and a `persist` on the refused path
        // would be a visible bug rather than a swallowed exception.
        $refusal = $ledger->recordEntry($reversal->source, $reversal)->err();

        if ($refusal->isSome()) {
            $this->periodRefusal = $refusal->expect('the branch above proves it is Some');

            return;
        }

        $this->requireRepository()->persist($ledger);
    }

    #[Then('the entry debits :account with :amount GBP')]
    public function theEntryDebits(string $account, string $amount): void
    {
        $this->assertLine(JournalSide::Debit, $account, $amount);
    }

    #[Then('the entry credits :account with :amount GBP')]
    public function theEntryCredits(string $account, string $amount): void
    {
        $this->assertLine(JournalSide::Credit, $account, $amount);
    }

    #[Then('each payout debits its own bank:')]
    public function eachPayoutDebitsItsOwnBank(TableNode $table): void
    {
        foreach ($table->getHash() as $row) {
            $entry = $this->postedEntryForTransaction($row['transaction'] ?? '');
            $expected = Money::of($row['amount'] ?? '0.00', $row['currency'] ?? 'GBP');
            $matched = false;

            foreach ($entry->lines as $line) {
                if (
                    $line->side !== JournalSide::Debit
                    || $line->account->code !== ($row['account'] ?? '')
                    || !$line->amount->getCurrency()->is($expected->getCurrency())
                    || !$line->amount->isEqualTo($expected)
                ) {
                    continue;
                }

                $matched = true;
            }

            if (!$matched) {
                throw new RuntimeException("Payout {$row['transaction']} does not debit {$row['account']}.");
            }
        }
    }

    #[Then('the ledger refuses the posting with :message')]
    public function theLedgerRefusesThePostingWith(string $message): void
    {
        $refusal = $this->periodRefusal ?? throw new RuntimeException('The ledger accepted it rather than refusing.');

        if ($refusal->message() !== $message) {
            throw new RuntimeException("Expected refusal \"{$message}\", got \"{$refusal->message()}\".");
        }
    }

    #[Then('the ledger refuses the close with :message')]
    public function theLedgerRefusesTheCloseWith(string $message): void
    {
        $refusal = $this->closeRefusal ?? throw new RuntimeException('The ledger closed rather than refusing.');

        if ($refusal !== $message) {
            throw new RuntimeException("Expected refusal \"{$message}\", got \"{$refusal}\".");
        }
    }

    #[Then('the ledger refuses the payout with :message')]
    public function theLedgerRefusesThePayoutWith(string $message): void
    {
        $refusal = $this->refusal ?? throw new RuntimeException('The payout was posted rather than refused.');

        if ($refusal->getMessage() !== $message) {
            throw new RuntimeException("Expected refusal \"{$message}\", got \"{$refusal->getMessage()}\".");
        }
    }

    /**
     * One account's net across every entry in the persisted stream, debits minus
     * credits — what a balance sheet would show for it, rather than one line of
     * one entry.
     */
    #[Then('across the ledger :account nets to :amount GBP')]
    public function acrossTheLedgerAnAccountNetsTo(string $account, string $amount): void
    {
        $net = Money::zero('GBP');

        foreach ($this->persistedEvents() as $event) {
            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            foreach ($event->entry->lines as $line) {
                if ($line->account->code !== $account) {
                    continue;
                }

                $net = $line->isDebit() ? $net->plus($line->amount) : $net->minus($line->amount);
            }
        }

        if (!$net->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException(
                "Expected {$account} to net to GBP {$amount} across the ledger, but it nets to {$net}.",
            );
        }
    }

    #[Then('the entry has exactly :count lines')]
    public function theEntryHasExactlyLines(string $count): void
    {
        $actual = $this->lastPostedEntry()->lines->count();

        if ($actual !== (int) $count) {
            throw new RuntimeException("Expected exactly {$count} journal lines, got {$actual}.");
        }
    }

    #[Then('no entry line touches :account')]
    public function noEntryLineTouches(string $account): void
    {
        foreach ($this->lastPostedEntry()->lines as $line) {
            if ($line->account->code === $account) {
                throw new RuntimeException("A journal line unexpectedly touches {$account}.");
            }
        }
    }

    #[Then('the income credited totals exactly :amount GBP')]
    public function theIncomeCreditedTotalsExactly(string $amount): void
    {
        $income = Money::zero('GBP');

        foreach ($this->lastPostedEntry()->lines as $line) {
            if (!($line->account->type === AccountType::Income && $line->side === JournalSide::Credit)) {
                continue;
            }

            $income = $income->plus($line->amount);
        }

        if (!$income->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected income credits of GBP {$amount}, got {$income}.");
        }
    }

    #[Then('the ledger stream records :recorded transaction and :posted posted journal entry')]
    #[Then('the ledger stream records :recorded transactions and :posted posted journal entries')]
    #[Then('the ledger stream records :recorded transactions and :posted posted journal entry')]
    #[Then('the ledger stream records :recorded transaction and :posted posted journal entries')]
    public function theLedgerStreamRecords(string $recorded, string $posted): void
    {
        [$transactions, $entries] = $this->persistedCounts();

        if ($transactions !== (int) $recorded || $entries !== (int) $posted) {
            throw new RuntimeException(
                "Expected {$recorded} recorded transactions and {$posted} posted entries, "
                . "got {$transactions} and {$entries} in the persisted stream.",
            );
        }
    }

    #[Then('the posted journal source is the transaction :transactionId')]
    public function thePostedJournalSourceIsTheTransaction(string $transactionId): void
    {
        if ($transactionId === '') {
            throw new RuntimeException('A transaction id cannot be empty.');
        }

        $source = $this->lastPostedEntry()->source;

        if (!$source->equals(JournalSource::fromTransaction(TransactionId::fromString($transactionId)))) {
            throw new RuntimeException('The posted journal source must reference the recorded transaction.');
        }
    }

    #[Then("the posted journal source references the order's placement event")]
    public function thePostedJournalSourceReferencesThePlacement(): void
    {
        $reference = $this->placementReference ?? throw new RuntimeException('The scenario placed no order.');
        $source = $this->lastPostedEntry()->source;

        if ($source->isTransaction() || !$source->equals(JournalSource::fromEvent($reference))) {
            throw new RuntimeException('The posted journal source must reference the order placement event.');
        }
    }

    private function openLedger(ChartOfAccounts $chart, DefaultPostingPolicy $policy): void
    {
        $this->messages = new InMemoryMessageRepository();
        $this->repository = new EventSourcedAggregateRootRepository(Ledger::class, $this->messages);
        $this->ledgerId = LedgerId::fromString('ledger-1');
        $this->chart = $chart;
        $this->policy = $policy;
        $this->placementReference = null;
        $this->placement = new DefaultPlacementPolicy();
        $this->refusal = null;
        $this->periodRefusal = null;
        $this->closeRefusal = null;

        $ledger = Ledger::open($this->ledgerId);
        $this->repository->persist($ledger);
    }

    private function journalPlacement(OrderTotals $totals, string $reference): void
    {
        if ($reference === '') {
            throw new RuntimeException('A placement reference cannot be empty.');
        }

        $source = JournalSource::fromEvent($reference);
        $entry = $this
            ->requirePlacementPolicy()
            ->postPlacement($source, Instant::of(1_750_000_000), $totals, $this->requireChart())
            ->expect('this placement must post an entry');

        $ledger = $this->retrieveLedger();
        $ledger->recordEntry($source, $entry);
        $this->requireRepository()->persist($ledger);
    }

    /** Brick's Instant has no parser, so a readable UTC wall-clock time is converted here. */
    private static function utc(string $localDateTime): Instant
    {
        return LocalDateTime::parse($localDateTime)->atTimeZone(TimeZone::utc())->getInstant();
    }

    private function postedEntryForTransaction(string $transactionId): JournalEntry
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString($transactionId));

        foreach ($this->persistedEvents() as $event) {
            if ($event instanceof JournalEntryPosted && $event->entry->source->equals($source)) {
                return $event->entry;
            }
        }

        throw new RuntimeException("No posted entry for transaction {$transactionId}.");
    }

    private function requirePlacementPolicy(): PlacementPolicy
    {
        return $this->placement ?? throw new RuntimeException('The scenario has no ledger.');
    }

    private function assertLine(JournalSide $side, string $account, string $amount): void
    {
        foreach ($this->lastPostedEntry()->lines as $line) {
            if (
                $line->side === $side
                && $line->account->code === $account
                && $line->amount->isEqualTo(Money::of($amount, 'GBP'))
            ) {
                return;
            }
        }

        throw new RuntimeException("No {$side->value} line on {$account} for GBP {$amount} in the posted entry.");
    }

    /**
     * The most recent JournalEntryPosted read back from the PERSISTED stream —
     * assertions never inspect entries the steps constructed locally.
     */
    private function lastPostedEntry(): JournalEntry
    {
        $entry = null;

        foreach ($this->persistedEvents() as $event) {
            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            $entry = $event->entry;
        }

        return $entry ?? throw new RuntimeException('The persisted ledger stream has no posted journal entry.');
    }

    /**
     * @return array{0: int, 1: int} recorded transactions and posted entries in the persisted stream
     */
    private function persistedCounts(): array
    {
        $transactions = 0;
        $entries = 0;

        foreach ($this->persistedEvents() as $event) {
            if ($event instanceof TransactionRecorded) {
                ++$transactions;
            }

            if ($event instanceof JournalEntryPosted) {
                ++$entries;
            }
        }

        return [$transactions, $entries];
    }

    /**
     * @return iterable<object>
     */
    private function persistedEvents(): iterable
    {
        $messages = $this->messages ?? throw new RuntimeException('The scenario has no ledger.');
        $ledgerId = $this->ledgerId ?? throw new RuntimeException('The scenario has no ledger.');

        foreach ($messages->retrieveAll($ledgerId) as $message) {
            yield $message->payload();
        }
    }

    private function retrieveLedger(): Ledger
    {
        $ledgerId = $this->ledgerId ?? throw new RuntimeException('The scenario has no ledger.');

        return $this->requireRepository()->retrieve($ledgerId);
    }

    /**
     * @return EventSourcedAggregateRootRepository<Ledger>
     */
    private function requireRepository(): EventSourcedAggregateRootRepository
    {
        return $this->repository ?? throw new RuntimeException('The scenario has no ledger repository.');
    }

    private function requireChart(): ChartOfAccounts
    {
        return $this->chart ?? throw new RuntimeException('The scenario has no chart of accounts.');
    }

    private function requirePolicy(): DefaultPostingPolicy
    {
        return $this->policy ?? throw new RuntimeException('The scenario has no posting policy.');
    }
}
