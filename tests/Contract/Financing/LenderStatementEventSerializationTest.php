<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class LenderStatementEventSerializationTest extends TestCase
{
    private static function lender(): Provider
    {
        return Provider::fromString('acme_lender');
    }

    private static function line(string $id = 'ADV-1', string $amount = '900.00'): LenderStatementLine
    {
        return new LenderStatementLine(new ExternalRef(self::lender(), 'advance', $id), Money::of($amount, 'GBP'));
    }

    private static function report(LenderStatementLine ...$lines): LenderStatementReport
    {
        return new LenderStatementReport(
            self::lender(),
            'STMT-1',
            Money::of('400.00', 'GBP'),
            Instant::of(1_750_000_000),
            ...$lines,
        );
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function lenderStatementEvents(): iterable
    {
        yield 'ingested with two lines' => [
            new LenderStatementIngested(self::report(self::line(), self::line('CLAW-1', '-500.00'))),
            'billing.lender_statement.ingested',
        ];
        yield 'ingested with no lines' => [
            new LenderStatementIngested(self::report()),
            'billing.lender_statement.ingested',
        ];
        yield 'line matched' => [
            new LenderStatementLineMatched(self::line('CLAW-1', '-500.00')),
            'billing.lender_statement.line_matched',
        ];
        yield 'unmatched line discrepancy' => [
            new LenderStatementDiscrepancyDetected(LenderStatementDiscrepancy::unmatchedLine(self::line())),
            'billing.lender_statement.discrepancy_detected',
        ];
        yield 'amount mismatch discrepancy' => [
            new LenderStatementDiscrepancyDetected(LenderStatementDiscrepancy::amountMismatch(self::line(), Money::of(
                '950.00',
                'GBP',
            ))),
            'billing.lender_statement.discrepancy_detected',
        ];
        yield 'net mismatch discrepancy' => [
            new LenderStatementDiscrepancyDetected(LenderStatementDiscrepancy::netMismatch(
                Money::of('400.00', 'GBP'),
                Money::of('900.00', 'GBP'),
            )),
            'billing.lender_statement.discrepancy_detected',
        ];
        yield 'net recorded' => [
            new LenderStatementNetRecorded(
                new Transaction(
                    TransactionId::fromString('txn-net-1'),
                    new LenderPayment(),
                    Money::of('400.00', 'GBP'),
                    new ExternalRef(self::lender(), 'lender_payment', 'STMT-1'),
                    new Provenance(ProvenanceType::LenderStatement, 'stmt-1'),
                    Instant::of(1_750_000_000),
                ),
            ),
            'billing.lender_statement.net_recorded',
        ];
        yield 'netted to zero' => [new LenderStatementNettedToZero(), 'billing.lender_statement.netted_to_zero'];
    }

    #[Test]
    #[DataProvider('lenderStatementEvents')]
    public function lenderStatementEventsSerializeUnderTheirStableNamesAndRoundTrip(
        object $event,
        string $expectedName,
    ): void {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            $expectedName,
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the published-language name, not the class name.',
        );

        self::assertEquals($event, $serializer->unserializePayload($serialized)->payload());
    }

    #[Test]
    public function aNettedToZeroFactStoresNoPayload(): void
    {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message(new LenderStatementNettedToZero()));

        self::assertSame([], $serialized['payload']);
    }

    #[Test]
    public function theNetFactStoresTheLenderStatementProvenanceItWasRecordedUnder(): void
    {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message(new LenderStatementNetRecorded(
            new Transaction(
                TransactionId::fromString('txn-net-1'),
                new LenderPayment(),
                Money::of('400.00', 'GBP'),
                new ExternalRef(self::lender(), 'lender_payment', 'STMT-1'),
                new Provenance(ProvenanceType::LenderStatement, 'stmt-1'),
                Instant::of(1_750_000_000),
            ),
        )));

        self::assertSame('lender_payment', $serialized['payload']['type'] ?? null);
        self::assertSame(
            ['type' => 'lender_statement', 'reference' => 'stmt-1'],
            $serialized['payload']['provenance'] ?? null,
        );
    }
}
