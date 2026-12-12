<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WithdrawalId::class)]
final class WithdrawalIdentityTest extends TestCase
{
    #[Test]
    public function aWithdrawalIdIsAPlainDomainIdentifier(): void
    {
        $id = WithdrawalId::fromString('wd-1');

        self::assertInstanceOf(Identifier::class, $id);
        self::assertSame('wd-1', $id->toString());
    }

    #[Test]
    public function withdrawalIdsAreValueEqualByClassAndValue(): void
    {
        self::assertTrue(WithdrawalId::fromString('wd-1')->equals(WithdrawalId::fromString('wd-1')));
        self::assertFalse(WithdrawalId::fromString('wd-1')->equals(WithdrawalId::fromString('wd-2')));
    }
}
