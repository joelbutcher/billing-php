<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\ChargeOrCredit;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\JsonRoundTripMessageRepository;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\LenderIncentive;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\PriceMatchCredit;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\ResetsTransactionTypes;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

/**
 * A type of your own, registered at boot, is recorded by the ledger with its provenance
 * and external reference, and reads back from storage as itself.
 */
#[CoversNothing]
final class ConsumerTransactionTypeTest extends TestCase
{
    private const int AT = 1_772_359_200;

    use ResetsTransactionTypes;

    #[\Override]
    protected function tearDown(): void
    {
        self::resetTransactionTypes();
    }

    #[Test]
    public function aRegisteredTypeIsRecordedAndReadsBackFromStorageAsItself(): void
    {
        TransactionTypeNames::register(new LenderIncentive());
        $transaction = self::transaction(new LenderIncentive(), '150.00');

        $recorded = self::recordAndReadBack($transaction);

        self::assertInstanceOf(LenderIncentive::class, $recorded->type);
        self::assertTrue($recorded->externalRef->equals($transaction->externalRef));
        self::assertEquals($transaction->provenance, $recorded->provenance);
        self::assertTrue($recorded->money->isEqualTo($transaction->money));
    }

    #[Test]
    public function aRegisteredTypePostsTheAccountsItDeclares(): void
    {
        TransactionTypeNames::register(new LenderIncentive());

        $entry = new DefaultPostingPolicy()->post(
            self::transaction(new LenderIncentive(), '150.00'),
            new DefaultChartOfAccounts(),
        );

        self::assertSame(
            ['debit revenue 150.00', 'credit lender_clearing:acme_lender 150.00'],
            Vec\map($entry->lines, self::describe(...)),
        );
    }

    #[Test]
    public function aRegisteredTypeThatReversesASaleRelievesTheTaxItCarries(): void
    {
        TransactionTypeNames::register(new PriceMatchCredit());
        $transaction = self::transaction(new PriceMatchCredit(), '120.00', [new TaxTotal('TAX', self::gbp('20.00'))]);

        $entry = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts());
        $recorded = self::recordAndReadBack($transaction);

        self::assertSame(
            [
                'debit credit_notes 100.00',
                'debit tax_liability:TAX 20.00',
                'credit accounts_receivable 120.00',
            ],
            Vec\map($entry->lines, self::describe(...)),
        );
        self::assertEquals($transaction->taxes, $recorded->taxes);
    }

    #[Test]
    public function aTypeOfYourOwnCannotBothRecordAndReverseASupply(): void
    {
        try {
            TransactionTypeNames::register(new ChargeOrCredit());
            self::fail('A type implementing both markers should have been refused.');
        } catch (InvalidArgumentException $refusal) {
            self::assertStringContainsString('Transaction type "x_charge_or_credit" (', $refusal->getMessage());
            self::assertStringContainsString(
                'implements both RecordsSupply and ReversesSupply',
                $refusal->getMessage(),
            );
        }

        // Nothing was registered, so the name cannot be read back.
        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "x_charge_or_credit".');

        TransactionTypeNames::default()->named('x_charge_or_credit');
    }

    #[Test]
    public function anUnregisteredTypeOfYourOwnIsRefused(): void
    {
        $incentive = self::transaction(new LenderIncentive(), '150.00');

        AggregateScenario::for(
            Ledger::class,
            LedgerId::fromString('ledger-1'),
        )->when(static fn(Ledger $ledger) => $ledger->recordTransaction($incentive, new DefaultPostingPolicy()->post(
            $incentive,
            new DefaultChartOfAccounts(),
        )))->thenFailsWith(
            LedgerUnsupportedTransactionType::class,
            'its wire name "x_lender_incentive" is not registered',
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function transaction(TransactionType $type, string $amount, array $taxes = []): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            self::gbp($amount),
            new ExternalRef(Provider::fromString('acme_lender'), 'incentive', 'inc_1'),
            new Provenance(ProvenanceType::Manual, 'inc_1'),
            Instant::of(self::AT),
            $taxes,
        );
    }

    private static function recordAndReadBack(Transaction $transaction): Transaction
    {
        $messages = new InMemoryMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(
            Ledger::class,
            new JsonRoundTripMessageRepository($messages),
            decorator: new DefaultHeadersDecorator(BillingClassNames::inflector()),
            classNameInflector: BillingClassNames::inflector(),
        );
        $ledger = Ledger::open(LedgerId::fromString('ledger-1'));

        $ledger
            ->recordTransaction($transaction, new DefaultPostingPolicy()->post(
                $transaction,
                new DefaultChartOfAccounts(),
            ))
            ->expect('the ledger has no closed period');
        $repository->persist($ledger);

        foreach ($messages->retrieveAll(LedgerId::fromString('ledger-1')) as $message) {
            self::assertInstanceOf(Message::class, $message);
            $event = $message->payload();

            if ($event instanceof TransactionRecorded) {
                self::assertInstanceOf(Transaction::class, $event->transaction);

                return $event->transaction;
            }
        }

        self::fail('No transaction was recorded.');
    }

    private static function describe(JournalLine $line): string
    {
        return (
            ($line->isDebit() ? 'debit ' : 'credit ') . $line->account->code . ' ' . (string) $line->amount->getAmount()
        );
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
