<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\File;
use Psl\Str;
use Psl\Type;
use Psl\Vec;

/**
 * Everything billing v0.1.2 stored still reads back, and writes again as the same bytes.
 *
 * The fixtures under `Fixtures/v0.1.2/` were written by the v0.1.2 tag itself, before the
 * double-entry core moved to `joelbutcher/ledger` (see their README). Each message is read
 * through the one inflector billing ships and serialized again, headers included, and has
 * to match its stored line exactly. The streams are then replayed into their aggregates,
 * which must answer as the original ones did.
 *
 * Nothing here registers a transaction type: Composer's autoloader does that through
 * `bootstrap/ledger.php`, exactly as it would for a consumer replaying old streams.
 */
#[CoversNothing]
final class V012ReplayTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/Fixtures/v0.1.2/';

    /**
     * @return iterable<non-empty-string, array{non-empty-string}>
     */
    public static function storedLines(): iterable
    {
        foreach ([
            'ledger-stream',
            'agency-placement-stream',
            'principal-terms-stream',
            'embedded-transactions',
        ] as $file) {
            foreach (self::lines($file) as $index => $line) {
                yield $file . ':' . ($index + 1) => [$line];
            }
        }
    }

    #[Test]
    #[DataProvider('storedLines')]
    public function aStoredMessageReadsBackAndWritesTheSameBytes(string $line): void
    {
        $serializer = self::serializer();

        $message = $serializer->unserializePayload(self::row($line));

        self::assertSame($line, json_encode($serializer->serializeMessage($message), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theFixturesHoldEveryStreamTheyClaimTo(): void
    {
        self::assertCount(24, self::lines('ledger-stream'));
        self::assertCount(2, self::lines('agency-placement-stream'));
        self::assertCount(2, self::lines('principal-terms-stream'));
        self::assertCount(6, self::lines('embedded-transactions'));
    }

    /**
     * A redelivered fact is still refused after replay, and a period closed in v0.1.2 is
     * still closed: the ledger folded the old events into the same state.
     */
    #[Test]
    public function theLedgerStreamReplaysIntoTheSameBooks(): void
    {
        $messages = self::messages('ledger-stream');
        $ledger = self::repository(Ledger::class, $messages)->retrieve(LedgerId::fromString('ledger-gbp'));

        self::assertInstanceOf(Ledger::class, $ledger);
        self::assertSame(24, $ledger->aggregateRootVersion());

        $recorded = $messages[3]->payload();
        $posted = $messages[4]->payload();
        self::assertInstanceOf(TransactionRecorded::class, $recorded);
        self::assertInstanceOf(JournalEntryPosted::class, $posted);
        self::assertInstanceOf(Transaction::class, $recorded->transaction);
        self::assertInstanceOf(AdditionalCharge::class, $recorded->transaction->type);

        try {
            $ledger->recordTransaction($recorded->transaction, $posted->entry)->expect('the period is open');
            self::fail('A fact recorded in v0.1.2 should be refused when it is delivered again.');
        } catch (SourceAlreadyPosted $refusal) {
            self::assertTrue($refusal->source->equals(JournalSource::fromTransaction($recorded->transaction->id)));
        }

        $withdrawal = $messages[20]->payload();
        self::assertInstanceOf(JournalEntryPosted::class, $withdrawal);
        $probe = JournalSource::fromEvent('replay:probe');

        $refusal = $ledger
            ->recordEntry($probe, JournalEntry::of($probe, $withdrawal->entry->occurredAt, $withdrawal->entry->lines))
            ->expectErr('the stream closed January, and the probe is dated inside it');

        self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
        self::assertTrue($refusal->closedThrough->isEqualTo(Instant::of(1_769_904_000)));
    }

    #[Test]
    public function theAgencyPlacementStreamReplays(): void
    {
        $placement = self::repository(AgencyPlacement::class, self::messages('agency-placement-stream'))
            ->retrieve(AgencyPlacementId::fromString('agency_placement:order-1'));

        self::assertSame(2, $placement->aggregateRootVersion());
    }

    #[Test]
    public function thePrincipalTermsStreamReplaysIntoTheSameElections(): void
    {
        $terms = self::repository(PrincipalTerms::class, self::messages('principal-terms-stream'))
            ->retrieve(PrincipalTermsId::fromString('principal_terms:acme_insurer'));

        self::assertInstanceOf(PrincipalTerms::class, $terms);
        self::assertSame(2, $terms->aggregateRootVersion());
        self::assertSame(TaxSettlement::Principal, $terms->taxSettlementAt('LEVY', Instant::of(1_770_000_000)));
        self::assertSame(TaxSettlement::Agent, $terms->taxSettlementAt('LEVY', Instant::of(1_772_323_200)));
    }

    /**
     * Settlement and lender statements store a ledger fact inside their own events; each
     * reads back as billing's fact of its original type.
     */
    #[Test]
    public function aFactStoredInsideAnotherContextsEventReadsBackAsItsType(): void
    {
        $types = Vec\map(self::messages('embedded-transactions'), static function (Message $message): string {
            $event = $message->payload();
            $transaction = match (true) {
                $event instanceof SettlementFeeRecorded,
                $event instanceof SettlementPayoutRecorded,
                    => $event->transaction,
                $event instanceof LenderStatementNetRecorded => $event->transaction,
                default => self::fail('Unexpected event ' . $event::class),
            };

            return $transaction->type::class;
        });

        self::assertSame(
            [
                Fee::class,
                FeeReversal::class,
                Payout::class,
                PayoutReversal::class,
                LenderSettlement::class,
                LenderPayment::class,
            ],
            $types,
        );
    }

    #[Test]
    public function aCreditNoteKeepsTheTaxItStillOwes(): void
    {
        $recorded = self::messages('ledger-stream')[12]->payload();

        self::assertInstanceOf(TransactionRecorded::class, $recorded);
        self::assertInstanceOf(Transaction::class, $recorded->transaction);
        self::assertInstanceOf(CreditNote::class, $recorded->transaction->type);
        self::assertSame(['VAT' => '6.00', 'LEVY' => '-1.00'], self::taxes($recorded->transaction));
    }

    /**
     * @return array<string, string>
     */
    private static function taxes(Transaction $transaction): array
    {
        $taxes = [];

        foreach ($transaction->taxes as $tax) {
            $taxes[$tax->code] = (string) $tax->amount->getAmount();
        }

        return $taxes;
    }

    private static function serializer(): ConstructingMessageSerializer
    {
        return new ConstructingMessageSerializer(BillingClassNames::inflector());
    }

    /**
     * @template T of \EventSauce\EventSourcing\AggregateRoot
     *
     * @param class-string<T> $class
     * @param list<Message> $messages
     *
     * @return EventSourcedAggregateRootRepository<T>
     */
    private static function repository(string $class, array $messages): EventSourcedAggregateRootRepository
    {
        $store = new InMemoryMessageRepository();
        $store->persist(...$messages);

        return new EventSourcedAggregateRootRepository(
            $class,
            $store,
            classNameInflector: BillingClassNames::inflector(),
        );
    }

    /**
     * @return list<Message>
     */
    private static function messages(string $file): array
    {
        $serializer = self::serializer();

        return Vec\map(
            self::lines($file),
            static fn(string $line): Message => $serializer->unserializePayload(self::row($line)),
        );
    }

    /**
     * @return list<non-empty-string>
     */
    private static function lines(string $file): array
    {
        $lines = [];

        foreach (Str\split(File\read(self::FIXTURES . $file . '.jsonl'), "\n") as $line) {
            if ($line === '') {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function row(string $line): array
    {
        return Type\shape([
            'headers' => Type\dict(Type\string(), Type\mixed()),
            'payload' => Type\dict(Type\string(), Type\mixed()),
        ])->coerce(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
    }
}
