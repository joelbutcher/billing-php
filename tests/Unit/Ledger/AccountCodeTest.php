<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Core\Ledger\AccountCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountCode::class)]
final class AccountCodeTest extends TestCase
{
    #[Test]
    public function itJoinsARoleToItsDimension(): void
    {
        self::assertSame('gateway_clearing:stripe', AccountCode::dimensioned('gateway_clearing', 'stripe'));
    }

    #[Test]
    public function itRejectsAnEmptyDimensionRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bank');

        AccountCode::dimensioned('bank', '');
    }
}
