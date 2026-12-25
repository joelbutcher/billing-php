<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\RetiredTransactionTypes;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Adjustment;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Clawback;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\FinanceSettlement;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Remittance;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\RetiredTransactionType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Billing retired these names before its first public release and did not keep
 * how they posted. Each is held by a type so the name stays retired and a stored
 * fact of it still reads back; the type refuses every question about posting.
 */
#[CoversClass(RetiredTransactionType::class)]
#[CoversClass(Adjustment::class)]
#[CoversClass(FinanceSettlement::class)]
#[CoversClass(Clawback::class)]
#[CoversClass(Remittance::class)]
#[CoversClass(UnsupportedTransactionType::class)]
final class RetiredTransactionTypeTest extends TestCase
{
    /**
     * @return iterable<non-empty-string, array{RetiredTransactionType, non-empty-string}>
     */
    public static function retired(): iterable
    {
        yield 'adjustment' => [new Adjustment(), 'adjustment'];
        yield 'finance_settlement' => [new FinanceSettlement(), 'finance_settlement'];
        yield 'clawback' => [new Clawback(), 'clawback'];
        yield 'remittance' => [new Remittance(), 'remittance'];
    }

    /**
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('retired')]
    public function itHoldsItsRetiredWireName(RetiredTransactionType $type, string $wireName): void
    {
        self::assertSame($wireName, $type->wireName());
    }

    /**
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('retired')]
    public function itHasNoDirection(RetiredTransactionType $type, string $wireName): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            "Transaction type \"{$wireName}\" was retired before the first public release, and how it posted was not "
            . 'kept, so it has no direction or accounts. It can never be recorded.',
        );

        $type->direction();
    }

    /**
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('retired')]
    public function itHasNoAccounts(RetiredTransactionType $type, string $wireName): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage("Transaction type \"{$wireName}\" was retired before the first public release");

        $type->forwardPair(
            new PostingContext(self::fact($type), new DefaultChartOfAccounts(), new SingleBank(), 'internal'),
        );
    }

    /**
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('retired')]
    public function aStoredFactOfItStillReadsBack(RetiredTransactionType $type, string $wireName): void
    {
        $stored = [
            'id' => 'txn-1',
            'type' => $wireName,
            'money' => ['amount' => '5.00', 'currency' => 'GBP'],
            'external_ref' => ['provider' => 'internal', 'type' => 'manual', 'id' => 'm-1'],
            'provenance' => ['type' => 'manual', 'reference' => 'm-1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ];

        $read = LedgerPayload::transactionFrom($stored);

        self::assertInstanceOf($type::class, $read->type);
        self::assertSame($stored, LedgerPayload::transaction($read));
    }

    /**
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('retired')]
    public function aNewFactOfItIsRefused(RetiredTransactionType $type, string $wireName): void
    {
        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . $type::class
            . " cannot be recorded: its wire name \"{$wireName}\" is retired by "
            . 'joelbutcher/billing.',
        );

        TransactionTypeRegistry::global()->assertRecordable(self::fact($type));
    }

    private static function fact(RetiredTransactionType $type): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('5.00', 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'manual', 'm-1'),
            new Provenance(ProvenanceType::Manual, 'm-1'),
            Instant::of(1_750_000_000),
        );
    }
}
