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
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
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
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSide;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use Psl\Exception\InvariantViolationException;
use Superscript\Monads\Option\None;

/**
 * Acceptance steps for the Ledger context and the Ordering to Ledger placement
 * flow. Every posting goes through a production policy and is persisted through
 * a real EventSauce repository. Every assertion reads back from the persisted
 * message stream, never from objects the steps built locally.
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

    private ?string $lastPlacement = null;

    private ?UnroutablePayout $refusal = null;

    private ?ClosedAccountingPeriod $periodRefusal = null;

    private ?string $closeRefusal = null;

    #[Given('a merchant ledger')]
    public function anOpenLedgerWithTheMerchantChart(): void
    {
        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy());
    }

    #[Given('a merchant ledger that pays out to bank :bank')]
    public function anOpenLedgerWithPayoutBank(string $bank): void
    {
        if ($bank === '') {
            throw new RuntimeException('A payout bank reference cannot be empty.');
        }

        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy(new SingleBank($bank)));
    }

    /**
     * Swaps only the placement policy. The chart and the ledger stay the same,
     * and only the account that takes the net amount changes. The default
     * recognises revenue at placement; a consumer whose service runs on past
     * placement registers this one instead.
     */
    #[Given('a merchant ledger that defers revenue')]
    public function anOpenLedgerDeferringRevenueRecognition(): void
    {
        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy());
        $this->placement = new DeferredRevenuePlacementPolicy();
    }

    #[Given('a merchant ledger that pays each currency out to its own bank:')]
    public function anOpenLedgerRoutingPayoutsByCurrency(TableNode $table): void
    {
        $routing = new BankPerCurrency();

        foreach ($table->getHash() as $row) {
            $routing = $routing->route($row['currency'] ?? '', $row['bank'] ?? '');
        }

        $this->openLedger(new DefaultChartOfAccounts(), new DefaultPostingPolicy($routing));
    }

    #[Given('an agency ledger')]
    public function anOpenLedgerWithTheAgencyChart(): void
    {
        $this->openLedger(new AgencyChartOfAccounts(), new DefaultPostingPolicy());
    }

    /**
     * Posts placement totals given straight to the policy. The entry's source is
     * the order's placement event, whose reference is built here from the order id.
     */
    #[When('order :order is placed for :amount GBP')]
    public function anOrderPlacementIsJournalled(string $order, string $amount): void
    {
        $this->journalPlacement(new OrderTotals(Money::of($amount, 'GBP'), []), self::placementOf($order));
    }

    /**
     * Places a real order through the Ordering aggregate and posts the totals
     * its placement event carries.
     */
    #[When('a customer places an order for :amount GBP')]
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

    #[When('order :order is placed for :amount GBP, including tax:')]
    public function anOrderPlacementWithTaxIsJournalled(string $order, string $amount, TableNode $table): void
    {
        $taxes = [];

        foreach ($table->getHash() as $row) {
            $code = $row['code'] ?? '';

            if ($code === '') {
                throw new RuntimeException('A tax code cannot be empty.');
            }

            $taxes[] = new TaxTotal($code, Money::of($row['amount'] ?? '0.00', 'GBP'));
        }

        $this->journalPlacement(new OrderTotals(Money::of($amount, 'GBP'), $taxes), self::placementOf($order));
    }

    /**
     * The whole taxed-placement path in one step, through PRODUCTION code: a
     * taxed line is priced by the real Ordering aggregate, the tax breakdown
     * rides the real OrderPlaced event, and the real placement policy splits
     * the entry.
     */
    #[When('a customer places an order for :net GBP plus :tax GBP of :code, with a :discount GBP discount')]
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
        $ledger->recordTransaction($transaction, $entry)->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    /**
     * The credit's ledger fact is derived by PRODUCTION code
     * ({@see CreditSource::toLedgerTransactionType()}), not chosen by this step —
     * so the scenario proves the mapping rather than restating it.
     */
    #[When("a :source credit of :amount GBP goes on the customer's balance")]
    public function aBalanceCreditFromSourceIsRecorded(string $source, string $amount): void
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
        $ledger
            ->recordTransaction($transaction, $this->requirePolicy()->post($transaction, $this->requireChart()))
            ->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    /**
     * A single-line return, written as the customer reads it: the credit note's
     * amount and tax are positive in the step and negated here, because a
     * returned line carries negative amounts on the order.
     */
    #[When(
        'the customer gets a :amount GBP credit note for a return, including :tax GBP of :code, and keeps it on their balance',
    )]
    public function aNettedCreditIsDisposedOfToTheCustomerBalance(string $amount, string $tax, string $code): void
    {
        $this->creditTheNettedCreditOf([[self::negated($amount), $code, self::negated($tax)]]);
    }

    /**
     * The same path for a document of several lines, one tax code each, so a
     * charge line the credit outweighs can leave its code on the credit as tax
     * still owed. A `returned` line is negated; a `charged` line is not.
     */
    #[When("a credit note with these lines is kept on the customer's balance:")]
    public function aNettedCreditOfSeveralLinesIsDisposedOfToTheCustomerBalance(TableNode $table): void
    {
        $lines = [];

        foreach ($table->getHash() as $row) {
            $amount = $row['amount'] ?? '';
            $tax = $row['tax'] ?? '';

            $lines[] = match ($row['line'] ?? '') {
                'returned' => [self::negated($amount), $row['code'] ?? '', self::negated($tax)],
                'charged' => [$amount, $row['code'] ?? '', $tax],
                default => throw new RuntimeException('A credit note line is either "returned" or "charged".'),
            };
        }

        $this->creditTheNettedCreditOf($lines);
    }

    private static function negated(string $amount): string
    {
        return (string) Money::of($amount, 'GBP')->negated()->getAmount();
    }

    /**
     * The taxed credit-note path through production code end to end: the real
     * Ordering aggregate places a taxed return that nets below zero and raises the
     * credit, tax and all, on `billing.order.netted_to_credit`. The real factory
     * turns that event into the credit-note transaction, the real posting policy
     * posts it, and the real ledger records it. Nothing here names the tax twice.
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
        $ledger
            ->recordTransaction($transaction, $this->requirePolicy()->post($transaction, $this->requireChart()))
            ->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    #[When('the books for :label are closed at the start of :date')]
    public function theAccountingPeriodIsClosedAt(string $label, string $date): void
    {
        if ($label === '') {
            throw new RuntimeException('An accounting period label cannot be empty.');
        }

        $ledger = $this->retrieveLedger();

        try {
            $ledger->closePeriod(new AccountingPeriod($label, self::startOf($date)));
        } catch (InvariantViolationException $refusal) {
            $this->closeRefusal = $refusal->getMessage();

            return;
        }

        $this->requireRepository()->persist($ledger);
    }

    #[When('order :order is placed for :amount GBP on :date')]
    public function anOrderPlacementDatedIsJournalled(string $order, string $amount, string $date): void
    {
        $source = JournalSource::fromEvent(self::placementOf($order));
        $entry = $this
            ->requirePlacementPolicy()
            ->postPlacement(
                $source,
                self::startOf($date),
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
        $ledger->recordTransaction($transaction, $entry)->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    #[When(
        ':total GBP is collected for principal :principal, split as :onward GBP owed to them, a :fee GBP fee and :commission GBP commission',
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
        $ledger->recordEntry($entry->source, $entry)->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    /**
     * Reverses the last placement this scenario posted, under its own event so
     * the reversal has a source distinct from the entry it undoes.
     */
    #[When('that entry is reversed')]
    public function thatEntryIsReversedUnderEvent(): void
    {
        $placement = $this->lastPlacement ?? throw new RuntimeException('The scenario posted no placement.');

        $reversal = $this->lastPostedEntry()->reversedAs(
            JournalSource::fromEvent("{$placement}:reversed"),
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
                    || $line->amount->getCurrency()->getCurrencyCode() !== $expected->getCurrency()->getCurrencyCode()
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

    #[Then('the ledger refuses the entry with :message')]
    public function theLedgerRefusesThePostingWith(string $message): void
    {
        $refusal = $this->periodRefusal ?? throw new RuntimeException('The ledger accepted it rather than refusing.');

        if ($refusal->message() !== $message) {
            throw new RuntimeException("Expected refusal \"{$message}\", got \"{$refusal->message()}\".");
        }
    }

    #[Then('the ledger refuses to close the books with :message')]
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
     * The tax liability for one code across every entry in the persisted stream,
     * as the amount still owed: credits minus debits, which is the account's
     * debits-minus-credits net with its sign turned round.
     */
    #[Then('the ledger shows :amount GBP of :code still owed')]
    public function acrossTheLedgerAnAccountNetsTo(string $amount, string $code): void
    {
        if ($code === '') {
            throw new RuntimeException('A tax code cannot be empty.');
        }

        $account = "tax_liability:{$code}";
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

        if (!$net->isEqualTo(Money::of($amount, 'GBP')->negated())) {
            throw new RuntimeException(
                "Expected GBP {$amount} of {$code} still owed across the ledger, but {$account} nets to {$net}.",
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

    #[Then('the entry posts nothing to :account')]
    public function noEntryLineTouches(string $account): void
    {
        foreach ($this->lastPostedEntry()->lines as $line) {
            if ($line->account->code === $account) {
                throw new RuntimeException("A journal line unexpectedly touches {$account}.");
            }
        }
    }

    #[Then('the entry credits exactly :amount GBP to income')]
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

    #[Then('the ledger now holds :recorded transaction and :posted journal entry')]
    #[Then('the ledger now holds :recorded transactions and :posted journal entries')]
    #[Then('the ledger now holds :recorded transactions and :posted journal entry')]
    #[Then('the ledger now holds :recorded transaction and :posted journal entries')]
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

    #[Then('the entry points back to transaction :transactionId')]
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

    #[Then("the entry points back to the order's placement")]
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
        $this->lastPlacement = null;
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

        $this->lastPlacement = $reference;
        $source = JournalSource::fromEvent($reference);
        $entry = $this
            ->requirePlacementPolicy()
            ->postPlacement($source, Instant::of(1_750_000_000), $totals, $this->requireChart())
            ->expect('this placement must post an entry');

        $ledger = $this->retrieveLedger();
        $ledger->recordEntry($source, $entry)->expect('the period is open');
        $this->requireRepository()->persist($ledger);
    }

    /** Midnight UTC at the start of a date, since Brick's Instant has no parser. */
    private static function startOf(string $date): Instant
    {
        return LocalDate::parse($date)->atTime(LocalTime::midnight())->atTimeZone(TimeZone::utc())->getInstant();
    }

    /** The placement event an order's entry points back to. */
    private static function placementOf(string $order): string
    {
        if ($order === '') {
            throw new RuntimeException('An order id cannot be empty.');
        }

        return "{$order}.placed";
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
