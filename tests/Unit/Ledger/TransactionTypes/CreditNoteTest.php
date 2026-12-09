<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditNote::class)]
final class CreditNoteTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('credit_note', new CreditNote()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new CreditNote()->direction());
    }

    #[Test]
    public function itCreditsTheBalanceAgainstContraIncome(): void
    {
        $context = self::context(new CreditNote(), residency: 'gateway:stripe');

        $declared = new CreditNote()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('credit_notes', $declared->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $declared->credit->code);
        self::assertSame('credit_notes', $posted->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $posted->credit->code);
    }
}
