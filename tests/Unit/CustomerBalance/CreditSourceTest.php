<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditSource::class)]
final class CreditSourceTest extends TestCase
{
    #[Test]
    public function itPinsTheStableWireValueOfEverySource(): void
    {
        self::assertSame('overpayment', CreditSource::Overpayment->value);
        self::assertSame('refund_to_balance', CreditSource::RefundToBalance->value);
        self::assertSame('goodwill', CreditSource::Goodwill->value);
        self::assertSame('credit_note', CreditSource::CreditNote->value);
        self::assertSame('prepayment', CreditSource::Prepayment->value);
    }

    #[Test]
    public function itIsMoneyOnlyWithNoNonMonetaryEntitlementSources(): void
    {
        self::assertCount(5, CreditSource::cases());
    }

    /**
     * @param non-empty-string $source
     * @param non-empty-string $reason
     */
    #[Test]
    #[DataProvider('sourceToReason')]
    public function everySourceMapsToItsGatewayNeutralBalanceReason(string $source, string $reason): void
    {
        self::assertSame($reason, CreditSource::from($source)->toBalanceReason()->value);
    }

    /**
     * @param non-empty-string $source
     * @param class-string<TransactionType> $type
     */
    #[Test]
    #[DataProvider('sourceToTransactionType')]
    public function everySourceMapsToTheLedgerFactThatRecordsWhoPaidForIt(string $source, string $type): void
    {
        self::assertInstanceOf($type, CreditSource::from($source)->toLedgerTransactionType());
    }

    #[Test]
    public function onlyCustomerFundedCreditsDebitReceivables(): void
    {
        // The whole rule in one assertion: a credit funded by the customer's own
        // money contras receivables, and one funded by the business does not.
        // Types are compared by wire name: two instances of one type are the same
        // type, so object identity would make every assertNotSame below vacuous.
        self::assertSame(
            CreditSource::Overpayment->toLedgerTransactionType()->wireName(),
            CreditSource::Prepayment->toLedgerTransactionType()->wireName(),
        );
        self::assertNotSame(
            CreditSource::Overpayment->toLedgerTransactionType()->wireName(),
            CreditSource::Goodwill->toLedgerTransactionType()->wireName(),
        );
        self::assertNotSame(
            CreditSource::Goodwill->toLedgerTransactionType()->wireName(),
            CreditSource::CreditNote->toLedgerTransactionType()->wireName(),
        );
        self::assertNotSame(
            CreditSource::CreditNote->toLedgerTransactionType()->wireName(),
            CreditSource::RefundToBalance->toLedgerTransactionType()->wireName(),
        );
    }

    /**
     * @return iterable<string, array{non-empty-string, class-string<TransactionType>}>
     */
    public static function sourceToTransactionType(): iterable
    {
        yield 'overpayment' => ['overpayment', BalanceCredit::class];
        yield 'prepayment' => ['prepayment', BalanceCredit::class];
        yield 'refund_to_balance' => ['refund_to_balance', RefundToBalance::class];
        yield 'goodwill' => ['goodwill', GoodwillCredit::class];
        yield 'credit_note' => ['credit_note', CreditNote::class];
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function sourceToReason(): iterable
    {
        yield 'overpayment' => ['overpayment', BalanceReason::Overpayment->value];
        yield 'refund_to_balance' => ['refund_to_balance', BalanceReason::RefundToBalance->value];
        yield 'goodwill' => ['goodwill', BalanceReason::Goodwill->value];
        yield 'credit_note' => ['credit_note', BalanceReason::CreditNote->value];
        yield 'prepayment' => ['prepayment', BalanceReason::Other->value];
    }
}
