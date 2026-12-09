<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountReference::class)]
final class AccountReferenceTest extends TestCase
{
    #[Test]
    public function itExposesItsCodeAndType(): void
    {
        $account = new AccountReference(AccountType::Asset, 'accounts_receivable');

        self::assertSame('accounts_receivable', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function itRejectsAnEmptyCode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AccountReference(AccountType::Asset, '');
    }

    #[Test]
    public function itIsEqualWhenTypeAndCodeMatch(): void
    {
        self::assertTrue(new AccountReference(AccountType::Asset, 'bank:acme')->equals(new AccountReference(
            AccountType::Asset,
            'bank:acme',
        )));
    }

    #[Test]
    public function itDiffersWhenTheCodeDiffers(): void
    {
        self::assertFalse(new AccountReference(AccountType::Asset, 'bank:acme')->equals(new AccountReference(
            AccountType::Asset,
            'bank:other',
        )));
    }

    #[Test]
    public function itDiffersWhenTheTypeDiffers(): void
    {
        self::assertFalse(new AccountReference(AccountType::Asset, 'revenue')->equals(new AccountReference(
            AccountType::Income,
            'revenue',
        )));
    }
}
