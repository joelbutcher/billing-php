<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JournalLine::class)]
#[CoversClass(JournalSide::class)]
final class JournalLineTest extends TestCase
{
    #[Test]
    public function aDebitExposesItsAccountAmountAndSide(): void
    {
        $account = new AccountReference(AccountType::Asset, 'accounts_receivable');
        $line = JournalLine::debit($account, Money::of('42.00', 'GBP'));

        self::assertSame($account, $line->account);
        self::assertSame(JournalSide::Debit, $line->side);
        self::assertTrue($line->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($line->isDebit());
        self::assertFalse($line->isCredit());
    }

    #[Test]
    public function aCreditExposesTheCreditSide(): void
    {
        $line = JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP'));

        self::assertSame(JournalSide::Credit, $line->side);
        self::assertTrue($line->isCredit());
        self::assertFalse($line->isDebit());
    }

    #[Test]
    public function itRejectsAZeroAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        JournalLine::debit(new AccountReference(AccountType::Asset, 'bank:acme'), Money::zero('GBP'));
    }

    #[Test]
    public function itRejectsANegativeAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        JournalLine::credit(new AccountReference(AccountType::Asset, 'bank:acme'), Money::of('-1.00', 'GBP'));
    }
}
