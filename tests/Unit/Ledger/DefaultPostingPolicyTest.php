<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\JournalSourceType;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PriceReduction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefaultPostingPolicy::class)]
#[CoversClass(UnsupportedTransactionType::class)]
#[CoversClass(UnroutablePayout::class)]
final class DefaultPostingPolicyTest extends TestCase
{
    private const string PROVIDER = 'stripe';
    private const string LENDER = 'acme_lender';
    private const string PAYOUT_REF = 'po_123';

    private DefaultPostingPolicy $policy;
    private DefaultChartOfAccounts $chart;

    protected function setUp(): void
    {
        $this->policy = new DefaultPostingPolicy();
        $this->chart = new DefaultChartOfAccounts();
    }

    /**
     * @return iterable<string, array{TransactionType, string, string, string}>
     */
    public static function postingPairs(): iterable
    {
        // type, provider dimension, expected Dr code, expected Cr code
        yield 'charge (allocation)' => [
            new Charge(),
            self::PROVIDER,
            'gateway_clearing:stripe',
            'accounts_receivable',
        ];
        yield 'lender advance' => [
            new LenderAdvance(),
            self::LENDER,
            'lender_clearing:acme_lender',
            'accounts_receivable',
        ];
        yield 'lender payment' => [new LenderPayment(), self::LENDER, 'lender_clearing:acme_lender', 'bank:default'];
        yield 'refund' => [new Refund(), self::PROVIDER, 'refunds', 'gateway_clearing:stripe'];
        yield 'refund reversal' => [new RefundReversal(), self::PROVIDER, 'gateway_clearing:stripe', 'refunds'];
        yield 'chargeback' => [new Chargeback(), self::PROVIDER, 'chargebacks', 'gateway_clearing:stripe'];
        yield 'chargeback reversal' => [
            new ChargebackReversal(),
            self::PROVIDER,
            'gateway_clearing:stripe',
            'chargebacks',
        ];
        yield 'fee' => [new Fee(), self::PROVIDER, 'gateway_fees:stripe', 'gateway_clearing:stripe'];
        yield 'payout' => [new Payout(), self::PROVIDER, 'bank:default', 'gateway_clearing:stripe'];
        yield 'fee reversal' => [new FeeReversal(), self::PROVIDER, 'gateway_clearing:stripe', 'gateway_fees:stripe'];
        yield 'payout reversal' => [new PayoutReversal(), self::PROVIDER, 'gateway_clearing:stripe', 'bank:default'];
        yield 'commission' => [
            new Commission(),
            self::LENDER,
            'lender_clearing:acme_lender',
            'commission_income:acme_lender',
        ];
        yield 'advance_clawback' => [new AdvanceClawback(), self::LENDER, 'clawbacks', 'lender_clearing:acme_lender'];
        yield 'balance credit' => [
            new BalanceCredit(),
            self::PROVIDER,
            'accounts_receivable',
            'customer_balance:internal',
        ];
        yield 'balance debit' => [
            new BalanceDebit(),
            self::PROVIDER,
            'customer_balance:internal',
            'accounts_receivable',
        ];
        yield 'additional charge' => [new AdditionalCharge(), self::PROVIDER, 'accounts_receivable', 'revenue'];
        yield 'price reduction' => [new PriceReduction(), self::PROVIDER, 'credit_notes', 'accounts_receivable'];
        yield 'dispute fee' => [
            new DisputeFee(),
            self::PROVIDER,
            'dispute_fees:stripe',
            'gateway_clearing:stripe',
        ];
        yield 'write off' => [
            new WriteOff(),
            self::PROVIDER,
            'bad_debt',
            'accounts_receivable',
        ];
        yield 'goodwill credit' => [
            new GoodwillCredit(),
            self::PROVIDER,
            'goodwill_credits',
            'customer_balance:internal',
        ];
        yield 'credit note' => [
            new CreditNote(),
            self::PROVIDER,
            'credit_notes',
            'customer_balance:internal',
        ];
        yield 'refund to balance' => [
            new RefundToBalance(),
            self::PROVIDER,
            'refunds',
            'customer_balance:internal',
        ];
    }

    #[Test]
    #[DataProvider('postingPairs')]
    public function itPostsTheDefaultPairForEachType(
        TransactionType $type,
        string $provider,
        string $expectedDebit,
        string $expectedCredit,
    ): void {
        $entry = $this->policy->post($this->transaction($type, $provider), $this->chart);

        self::assertCount(2, $entry->lines);

        $debit = $entry->lines->at(0);
        $credit = $entry->lines->at(1);

        self::assertSame(JournalSide::Debit, $debit->side, 'The first line must be the debit.');
        self::assertSame($expectedDebit, $debit->account->code);

        self::assertSame(JournalSide::Credit, $credit->side, 'The second line must be the credit.');
        self::assertSame($expectedCredit, $credit->account->code);

        self::assertTrue($debit->amount->isEqualTo(Money::of('42.00', 'GBP')), 'The debit carries the full amount.');
        self::assertTrue($credit->amount->isEqualTo(Money::of('42.00', 'GBP')), 'The credit carries the full amount.');
    }

    #[Test]
    public function everyPostedEntryCarriesTheTransactionProvenance(): void
    {
        $entry = $this->policy->post($this->transaction(new Charge(), self::PROVIDER), $this->chart);

        self::assertTrue($entry->source->equals(JournalSource::fromTransaction(TransactionId::fromString('txn-1'))));
        self::assertSame(JournalSourceType::Transaction, $entry->source->type);
        self::assertTrue($entry->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function aRemittanceDebitsThePrincipalCreditorAndCreditsTheRoutedBank(): void
    {
        $policy = new DefaultPostingPolicy(new BankPerCurrency()->route('GBP', 'gbp_held'));

        $entry = $policy->post(
            $this->transaction(new PrincipalRemittance(), 'acme_principal'),
            new AgencyChartOfAccounts(),
        );

        self::assertSame(
            ['Dr principal_creditor:acme_principal 42.00', 'Cr held_money_bank:gbp_held 42.00'],
            self::lines($entry),
        );
    }

    #[Test]
    public function aRemittanceOnTheMerchantChartIsRefusedBeforeAnyEntryExists(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('needs a chart with a principal account');

        $this->policy->post($this->transaction(new PrincipalRemittance(), 'acme_principal'), $this->chart);
    }

    #[Test]
    public function aRemittanceInACurrencyWithNoBankRouteIsUnroutable(): void
    {
        $policy = new DefaultPostingPolicy(new BankPerCurrency()->route('EUR', 'eur_held'));

        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('No payout bank is routed for GBP.');

        $policy->post($this->transaction(new PrincipalRemittance(), 'acme_principal'), new AgencyChartOfAccounts());
    }

    #[Test]
    public function onThePrincipalBasisARemittanceLeavesThePrincipalMoneyAccount(): void
    {
        $policy = new DefaultPostingPolicy(new SingleBank('gbp'));

        $entry = $policy->post(
            $this->transaction(new PrincipalRemittance(), 'acme_principal'),
            new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Principal)),
        );

        self::assertSame(
            ['Dr principal_creditor:acme_principal 42.00', 'Cr principal_money_bank:gbp 42.00'],
            self::lines($entry),
        );
    }

    #[Test]
    public function forCustomersAGatewayPayoutLandsInTheCustomerMoneyAccount(): void
    {
        $policy = new DefaultPostingPolicy(new SingleBank('gbp'));

        $entry = $policy->post(
            $this->transaction(new Payout(), self::PROVIDER),
            new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Customers)),
        );

        self::assertSame(['Dr customer_money_bank:gbp 42.00', 'Cr gateway_clearing:stripe 42.00'], self::lines($entry));
    }

    #[Test]
    public function aTransferOfMoneyRoutedToTheOwnBasisIsUnroutable(): void
    {
        $policy = new DefaultPostingPolicy(new SingleBank('gbp'));

        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('Transaction type "transfer_to_operating" moves money held for others, but its money is routed to the '
        . 'Own basis.');

        $policy->post(
            $this->transaction(new TransferToOperating(), 'acme'),
            new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Own)),
        );
    }

    #[Test]
    public function aTransferOnAChartWithOneKindOfBankIsRefusedBeforeAnyEntryExists(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type "transfer_from_operating" moves money between the operating account and money held for '
            . 'others, and needs a chart that keeps them apart; '
            . AgencyChartOfAccounts::class
            . ' does not.',
        );

        $this->policy->post($this->transaction(new TransferFromOperating(), 'stripe'), new AgencyChartOfAccounts());
    }

    #[Test]
    public function thePayoutBankReferenceIsSuppliedThroughPolicyConfiguration(): void
    {
        $acmeBank = new DefaultPostingPolicy(new SingleBank('acme_bank_gbp'));
        $otherBank = new DefaultPostingPolicy(new SingleBank('other_bank_gbp'));

        $payout = $this->transaction(new Payout(), self::PROVIDER);

        self::assertSame('bank:acme_bank_gbp', $acmeBank->post($payout, $this->chart)->lines->at(0)->account->code);
        self::assertSame('bank:other_bank_gbp', $otherBank->post($payout, $this->chart)->lines->at(0)->account->code);
    }

    #[Test]
    public function oneLedgerCanPayOutToMoreThanOneBank(): void
    {
        // The bank is resolved from the payout being posted, not fixed on the
        // policy instance, so ONE policy instance can pay out to a different
        // account per currency.
        $policy = new DefaultPostingPolicy(
            new BankPerCurrency()
                ->route('GBP', 'acme_bank_gbp')
                ->route('EUR', 'acme_bank_eur'),
        );

        self::assertSame(
            'bank:acme_bank_gbp',
            $policy->post($this->payout('500.00', 'GBP'), $this->chart)->lines->at(0)->account->code,
        );
        self::assertSame(
            'bank:acme_bank_eur',
            $policy->post($this->payout('500.00', 'EUR'), $this->chart)->lines->at(0)->account->code,
        );
    }

    /**
     * @return iterable<string, array{TransactionType, string, string}>
     */
    public static function supplyReversals(): iterable
    {
        // type, the income side it reverses, the destination it credits
        yield 'refund' => [new Refund(), 'refunds', 'gateway_clearing:stripe'];
        yield 'refund to balance' => [new RefundToBalance(), 'refunds', 'customer_balance:internal'];
        yield 'credit note' => [new CreditNote(), 'credit_notes', 'customer_balance:internal'];
        yield 'price reduction' => [new PriceReduction(), 'credit_notes', 'accounts_receivable'];
    }

    /**
     * The mirror of a taxed placement: the net comes off the income side, each
     * code's tax comes off its liability, and the destination takes the gross.
     */
    #[Test]
    #[DataProvider('supplyReversals')]
    public function aTaxedSupplyReversalRelievesEachCodeOfItsTax(
        TransactionType $type,
        string $income,
        string $destination,
    ): void {
        $entry = $this->policy->post($this->taxed($type, '126.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]), $this->chart);

        self::assertSame(
            [
                "Dr {$income} 100.00",
                'Dr tax_liability:VAT_STD 20.00',
                'Dr tax_liability:VAT_RED 6.00',
                "Cr {$destination} 126.00",
            ],
            self::lines($entry),
        );
    }

    #[Test]
    #[DataProvider('supplyReversals')]
    public function anUntaxedSupplyReversalStillPostsItsGrossWhole(
        TransactionType $type,
        string $income,
        string $destination,
    ): void {
        self::assertSame(
            ["Dr {$income} 42.00", "Cr {$destination} 42.00"],
            self::lines($this->policy->post($this->transaction($type, self::PROVIDER), $this->chart)),
        );
    }

    /** A credit that is all tax earns nothing back, so no zero line is attempted against income. */
    #[Test]
    public function aCreditThatIsPureTaxReliefTouchesNoIncome(): void
    {
        $entry = $this->policy->post($this->taxed(new CreditNote(), '20.00', [new TaxTotal('VAT_STD', Money::of(
            '20.00',
            'GBP',
        ))]), $this->chart);

        self::assertSame(['Dr tax_liability:VAT_STD 20.00', 'Cr customer_balance:internal 20.00'], self::lines($entry));
    }

    /**
     * A code the credit still owes — a charge line's tax it outweighed — raises
     * the liability instead, and a zero-rated code moves nothing.
     */
    #[Test]
    public function aNegativeCodeIsCreditedAndAZeroCodePostsNothing(): void
    {
        $entry = $this->policy->post($this->taxed(new CreditNote(), '20.00', [
            new TaxTotal('VAT_STD', Money::of('4.00', 'GBP')),
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
            new TaxTotal('VAT_RED', Money::of('-1.00', 'GBP')),
        ]), $this->chart);

        self::assertSame(
            [
                'Dr credit_notes 17.00',
                'Dr tax_liability:VAT_STD 4.00',
                'Cr tax_liability:VAT_RED 1.00',
                'Cr customer_balance:internal 20.00',
            ],
            self::lines($entry),
        );
    }

    /**
     * The split a placement makes, for a charge raised outside an order: the
     * receivable takes the gross, revenue the net and each code's liability its tax.
     */
    #[Test]
    public function aTaxedAdditionalChargeRaisesEachCodeOfItsTax(): void
    {
        $entry = $this->policy->post($this->taxed(new AdditionalCharge(), '126.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]), $this->chart);

        self::assertSame(
            [
                'Dr accounts_receivable 126.00',
                'Cr revenue 100.00',
                'Cr tax_liability:VAT_STD 20.00',
                'Cr tax_liability:VAT_RED 6.00',
            ],
            self::lines($entry),
        );
    }

    /**
     * A reversed refund stands the sale again: the clearing account takes the gross back,
     * and the tax the refund relieved is owed once more.
     */
    #[Test]
    public function aReversedTaxedRefundRaisesTheTaxItRelieved(): void
    {
        $entry = $this->policy->post($this->taxed(new RefundReversal(), '120.00', [
            new TaxTotal('LEVY', Money::of('20.00', 'GBP')),
        ]), $this->chart);

        self::assertSame(
            ['Dr gateway_clearing:stripe 120.00', 'Cr refunds 100.00', 'Cr tax_liability:LEVY 20.00'],
            self::lines($entry),
        );
    }

    /** A charge that is all tax earns nothing, so no zero line is attempted against revenue. */
    #[Test]
    public function aChargeThatIsPureTaxTouchesNoRevenue(): void
    {
        $entry = $this->policy->post($this->taxed(new AdditionalCharge(), '20.00', [new TaxTotal('VAT_STD', Money::of(
            '20.00',
            'GBP',
        ))]), $this->chart);

        self::assertSame(['Dr accounts_receivable 20.00', 'Cr tax_liability:VAT_STD 20.00'], self::lines($entry));
    }

    /**
     * @return list<string>
     */
    private static function lines(JournalEntry $entry): array
    {
        $lines = [];

        foreach ($entry->lines as $line) {
            $lines[] = self::line($line);
        }

        return $lines;
    }

    private static function line(JournalLine $line): string
    {
        return ($line->isDebit() ? 'Dr ' : 'Cr ') . $line->account->code . ' ' . $line->amount->getAmount();
    }

    /**
     * @param non-empty-string $amount
     * @param list<TaxTotal> $taxes
     */
    private function taxed(TransactionType $type, string $amount, array $taxes): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString(self::PROVIDER), 'ref', 'ref_1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000),
            $taxes,
        );
    }

    private function payout(string $amount, string $currency): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Payout(),
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString(self::PROVIDER), 'ref', self::PAYOUT_REF),
            new Provenance(ProvenanceType::Settlement, 'set_1'),
            Instant::of(1_750_000_000),
        );
    }

    private function transaction(TransactionType $type, string $provider): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString($provider), 'ref', self::PAYOUT_REF),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }
}
